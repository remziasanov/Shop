<?php

declare(strict_types=1);

namespace App\Services\Feeds;

use App\Enums\AgeRestriction;
use App\Enums\AttributeType;
use App\Enums\FeedBuildStatus;
use App\Enums\FeedBuildTrigger;
use App\Jobs\BuildYmlFeed;
use App\Models\Attribute;
use App\Models\FeedBuild;
use App\Models\Import;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Age\AgeRestrictionResolver;
use App\Services\Bundles\BundleAvailability;
use App\Services\Catalog\CategoryNode;
use App\Services\Catalog\CategoryTree;
use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\Measure;
use App\Services\Pricing\Priceable;
use App\Services\Pricing\PriceBook;
use App\Services\Pricing\PriceResolver;
use App\Services\Sales\AvailabilityService;
use App\Settings\CatalogSettings;
use App\Settings\LegalSettings;
use App\Settings\MarketingSettings;
use App\Support\Money;
use App\Support\ShopName;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use XMLReader;
use XMLWriter;

/**
 * The YML feed of the shop (FD-01…FD-11, D-227, D-228): one file for the «Гость» group on the private disk
 * (`feeds/yml.xml`), served by FeedController. A build is a chain of {@see BuildYmlFeed} jobs sharing a `run`:
 * every step reads products by ascending id in chunks of {@see CHUNK}, appends their offers to a part file and hands over
 * after {@see STEP_SECONDS}; the last job writes the header with the used categories in front of the part into a temporary
 * file next to the feed, checks it with XMLReader and renames it over the old one, so a reader never sees half a file.
 *
 * The state is a row of `feed_builds` (`trigger` and `cursor` are reserved words of MySQL: only the query builder, which
 * quotes them, touches them).
 */
final class YmlFeedBuilder
{
    public const DISK = 'local';

    public const PATH = 'feeds/yml.xml';

    public const PARTS_DIRECTORY = 'feeds/tmp';

    public const CHUNK = 200;

    public const STEP_SECONDS = 25;

    /** Cursor value of the job that publishes the file. */
    public const PUBLISH = -1;

    /** A running build that has not moved for this long is dead (FD-09). */
    public const STALE_MINUTES = 30;

    public const KEEP_BUILDS = 30;

    /** At most this many photos of a product are read (10 go into one offer). */
    private const IMAGES_PER_PRODUCT = 15;

    /** A build asked for while one runs or an import is working: built after it. */
    private const PENDING_KEY = 'feed:rebuild-pending';

    private const LOCK = 'feed:start';

    private int $chunk = self::CHUNK;

    public function __construct(
        private readonly FeedEligibility $eligibility,
        private readonly YmlOfferWriter $writer,
        private readonly PriceResolver $prices,
        private readonly AvailabilityService $availability,
        private readonly AgeRestrictionResolver $ages,
        private readonly CategoryTree $tree,
        private readonly BundleAvailability $bundles,
    ) {}

    /**
     * A builder that reads `$size` products per chunk (tests exercise the hand-over between jobs with small chunks).
     */
    public function withChunk(int $size): self
    {
        $copy = clone $this;
        $copy->chunk = max(1, $size);

        return $copy;
    }

    public function enabled(): bool
    {
        return app(MarketingSettings::class)->feed_enabled;
    }

    public function publishedPath(): string
    {
        return Storage::disk(self::DISK)->path(self::PATH);
    }

    public function isPublished(): bool
    {
        return is_file($this->publishedPath());
    }

    /**
     * Queue a build (FD-10). While an import or another build runs it is remembered and started afterwards. Nothing
     * happens while the feed is off.
     *
     * @return FeedBuild|null the started build
     */
    public function request(FeedBuildTrigger $trigger): ?FeedBuild
    {
        if (! $this->enabled()) {
            return null;
        }

        if (Import::anyRunning()) {
            Cache::put(self::PENDING_KEY, $trigger->value, now()->addDay());

            return null;
        }

        $build = $this->start($trigger);

        if ($build === null) {
            Cache::put(self::PENDING_KEY, $trigger->value, now()->addDay());

            return null;
        }

        BuildYmlFeed::dispatch($build->run);

        return $build;
    }

    /**
     * Start the build asked for while another one ran (FD-10).
     */
    public function servePending(): void
    {
        $pending = $this->pullPending();

        if ($pending !== null) {
            $this->request($pending);
        }
    }

    /**
     * The trigger of a request that was held back, once.
     */
    public function pullPending(): ?FeedBuildTrigger
    {
        $value = Cache::pull(self::PENDING_KEY);

        return is_string($value) ? FeedBuildTrigger::tryFrom($value) : null;
    }

    /**
     * Claim the single running build (FD-09); null while another one is alive.
     */
    public function start(FeedBuildTrigger $trigger): ?FeedBuild
    {
        $lock = Cache::lock(self::LOCK, 30);

        if (! $lock->get()) {
            return null;
        }

        try {
            if ($this->running() !== null) {
                return null;
            }

            $this->failStale();

            $build = FeedBuild::query()->create([
                'run' => (string) Str::uuid(),
                'status' => FeedBuildStatus::Running,
                'trigger' => $trigger,
                'cursor' => 0,
                'offers_count' => 0,
                'skipped' => [],
                'started_at' => now(),
            ]);

            Storage::disk(self::DISK)->put($this->partPath($build->run), '');
            Storage::disk(self::DISK)->put($this->categoriesPath($build->run), '');

            return $build;
        } finally {
            $lock->release();
        }
    }

    /**
     * The build that is alive right now.
     */
    public function running(): ?FeedBuild
    {
        return FeedBuild::query()
            ->where('status', FeedBuildStatus::Running)
            ->where('updated_at', '>=', now()->subMinutes(self::STALE_MINUTES))
            ->latest('id')
            ->first();
    }

    /**
     * Whether the interval since the start of the last successful build has passed (FD-10). Five minutes of slack keep
     * an hourly period from drifting to two hours, because the schedule runs a moment earlier than the previous build.
     */
    public function isDue(): bool
    {
        $last = FeedBuild::query()
            ->whereIn('status', [FeedBuildStatus::Completed, FeedBuildStatus::Empty, FeedBuildStatus::Skipped])
            ->latest('started_at')
            ->latest('id')
            ->first();

        if ($last === null) {
            return true;
        }

        $hours = max(1, app(MarketingSettings::class)->feed_interval_hours);

        return $last->started_at->lessThanOrEqualTo(now()->subHours($hours)->addMinutes(5));
    }

    /**
     * Read products after the cursor until the deadline or the end of the catalog.
     *
     * @param  float|null  $deadline  `microtime(true)` limit; null reads to the end
     * @return int|null the cursor to continue from, null when every product has been read (or the build is over)
     */
    public function step(string $run, int $cursor, ?float $deadline = null): ?int
    {
        $build = $this->find($run);

        if ($build === null || $this->eligibility->blockReason() !== null) {
            return null;
        }

        $disk = Storage::disk(self::DISK);
        $skipped = $build->skipped ?? [];
        $offers = $build->offers_count;
        $units = $this->numericUnits();
        $last = 0.0;

        do {
            $began = microtime(true);
            $products = $this->eligibility->productQuery()
                ->where('products.id', '>', $cursor)
                ->orderBy('products.id')
                ->limit($this->chunk)
                ->get([
                    'id', 'category_id', 'sku', 'name', 'slug', 'brand', 'short_description', 'description', 'attributes',
                    'final_price', 'display_old_price', 'price_on_request', 'sales_mode', 'age_restriction', 'stock_qty',
                    'reserved_qty', 'has_variants', 'is_active', 'weight_g', 'length_mm', 'width_mm', 'height_mm',
                    'kind', 'bundle_issue', 'bundle_has_choice',
                ]);

            if ($products->isEmpty()) {
                $cursor = null;

                break;
            }

            [$xml, $categories, $count] = $this->offersOf($products, $units, $skipped);

            if ($xml !== '') {
                file_put_contents($disk->path($this->partPath($run)), $xml, FILE_APPEND | LOCK_EX);
                file_put_contents($disk->path($this->categoriesPath($run)), implode("\n", $categories)."\n", FILE_APPEND | LOCK_EX);
            }

            $offers += $count;
            $cursor = (int) $products->last()->getKey();
            $build->forceFill(['cursor' => $cursor, 'offers_count' => $offers, 'skipped' => $skipped])->save();

            if ($products->count() < $this->chunk) {
                $cursor = null;

                break;
            }

            // A chunk that would not fit before the deadline, judging by the previous one, is left to the next job.
            $last = microtime(true) - $began;
        } while ($deadline === null || microtime(true) + $last < $deadline);

        return $cursor;
    }

    /**
     * Publish the file (the last job of the chain): header, categories, offers and closing tags are streamed into a
     * temporary file in the directory of the feed, checked and renamed over the old one. Without offers the file is removed.
     */
    public function finish(string $run): void
    {
        $build = $this->find($run);

        if ($build === null) {
            return;
        }

        if (! $this->enabled()) {
            $this->conclude($build, FeedBuildStatus::Skipped, __('feed.errors.disabled'), remove: true);

            return;
        }

        $reason = $this->eligibility->blockReason();

        if ($reason !== null) {
            $this->conclude($build, FeedBuildStatus::Skipped, __('feed.errors.'.$reason), remove: true);

            return;
        }

        if ($build->offers_count === 0) {
            $this->conclude($build, FeedBuildStatus::Empty, null, remove: true);

            return;
        }

        $disk = Storage::disk(self::DISK);
        $disk->makeDirectory('feeds');
        $temporary = $disk->path('feeds/.yml-'.$run.'.tmp');

        try {
            $this->assemble($temporary, $run);
            $this->check($temporary);
            clearstatcache(true, $temporary);
            $bytes = (int) filesize($temporary);
            @chmod($temporary, 0644);

            if (! @rename($temporary, $this->publishedPath())) {
                throw new FeedException('Cannot move the feed into place.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        $this->conclude($build, FeedBuildStatus::Completed, null, bytes: $bytes);
    }

    /**
     * Build the whole file at once, without the queue (tests, console).
     */
    public function buildNow(FeedBuildTrigger $trigger = FeedBuildTrigger::Manual): ?FeedBuild
    {
        $build = $this->start($trigger);

        if ($build === null) {
            return null;
        }

        try {
            $cursor = 0;

            while ($cursor !== null) {
                $cursor = $this->step($build->run, $cursor);
            }

            $this->finish($build->run);
        } catch (Throwable $e) {
            $this->fail($build->run, $e);

            throw $e;
        }

        return $build->refresh();
    }

    /**
     * A step threw (FD-09): the published file stays as it was.
     */
    public function fail(string $run, Throwable $e): void
    {
        $build = FeedBuild::query()->where('run', $run)->where('status', FeedBuildStatus::Running)->first();

        if ($build === null) {
            return;
        }

        // Only our own messages are kept: others may quote product data (a query with its values).
        $this->conclude($build, FeedBuildStatus::Failed, $e instanceof FeedException ? $e->getMessage() : class_basename($e));
    }

    /**
     * The feed was switched off (FD-02): the file goes, a running build is abandoned.
     */
    public function disable(): void
    {
        Cache::forget(self::PENDING_KEY);
        Storage::disk(self::DISK)->delete(self::PATH);

        FeedBuild::query()->where('status', FeedBuildStatus::Running)->get()
            ->each(fn (FeedBuild $build) => $this->conclude($build, FeedBuildStatus::Skipped, __('feed.errors.disabled')));
    }

    /**
     * Whether the last two finished builds both failed (FD-12, dashboard warning).
     */
    public function failedTwiceInRow(): bool
    {
        $statuses = FeedBuild::query()
            ->where('status', '!=', FeedBuildStatus::Running)
            ->latest('id')
            ->limit(2)
            ->pluck('status');

        return $statuses->count() === 2 && $statuses->every(fn (FeedBuildStatus $status): bool => $status === FeedBuildStatus::Failed);
    }

    /**
     * Keep the last {@see KEEP_BUILDS} rows (FD-09); returns how many were removed.
     */
    public function pruneBuilds(): int
    {
        $keep = FeedBuild::query()->latest('id')->limit(self::KEEP_BUILDS)->pluck('id');

        return $keep->count() < self::KEEP_BUILDS
            ? 0
            : FeedBuild::query()->where('id', '<', (int) $keep->min())->delete();
    }

    private function find(string $run): ?FeedBuild
    {
        return FeedBuild::query()->where('run', $run)->where('status', FeedBuildStatus::Running)->first();
    }

    private function failStale(): void
    {
        FeedBuild::query()->where('status', FeedBuildStatus::Running)->get()
            ->each(fn (FeedBuild $build) => $this->conclude($build, FeedBuildStatus::Failed, __('feed.errors.stale')));
    }

    private function conclude(FeedBuild $build, FeedBuildStatus $status, ?string $error, bool $remove = false, ?int $bytes = null): void
    {
        $disk = Storage::disk(self::DISK);

        if ($remove) {
            $disk->delete(self::PATH);
        }

        $disk->delete([$this->partPath($build->run), $this->categoriesPath($build->run)]);
        $build->forceFill(['status' => $status, 'error' => $error, 'bytes' => $bytes, 'finished_at' => now()])->save();
        $this->pruneBuilds();
    }

    private function partPath(string $run): string
    {
        return self::PARTS_DIRECTORY.'/'.$run.'.part';
    }

    private function categoriesPath(string $run): string
    {
        return self::PARTS_DIRECTORY.'/'.$run.'.categories';
    }

    /**
     * Offers of one chunk: everything is loaded at once (at most 12 queries per chunk, NF-76).
     *
     * @param  Collection<int, Product>  $products
     * @param  array<string, string>  $units  numeric characteristic name => unit
     * @param  array<string, int>  $skipped
     * @return array{0: string, 1: list<int>, 2: int} XML, category ids of the written offers, their number
     */
    private function offersOf(Collection $products, array $units, array &$skipped): array
    {
        $cards = $products->filter(fn (Product $product): bool => (bool) $product->has_variants)->keyBy('id');
        $variants = new Collection;
        $values = [];
        $labels = [];

        if ($cards->isNotEmpty()) {
            $variants = ProductVariant::query()
                ->whereIn('product_id', $cards->keys()->all())
                ->where('is_active', true)
                ->orderBy('product_id')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            foreach ($variants as $variant) {
                $variant->setRelation('product', $cards->get($variant->product_id));
            }

            [$values, $labels] = $this->optionValues($variants);
        }

        $images = $this->images($products);
        $byProduct = $variants->groupBy('product_id');
        $group = $this->eligibility->group();

        /** @var list<Priceable> $priced */
        $priced = [...$products->reject(fn (Product $product): bool => (bool) $product->has_variants)->all(), ...$variants->all()];
        $book = $this->prices->preload($priced, $group);

        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->setIndent(true);
        $categories = [];
        $count = 0;

        // BN-30: bundles go out only when asked for, with the live figure of one batch (three queries).
        $bundles = app(CatalogSettings::class)->bundle_feed_enabled;

        if ($bundles) {
            // BN-71: a bundle with a choice is never exported, nothing is read for it.
            $this->bundles->hydrateAll($products->reject(fn (Product $product): bool => (bool) $product->bundle_has_choice));
        }

        foreach ($products as $product) {
            // A platform cannot sell «a set, pick the size later».
            if ($product->bundle_has_choice) {
                $skipped['bundle_choice'] = ($skipped['bundle_choice'] ?? 0) + 1;

                continue;
            }

            if (! $bundles && $product->isBundle()) {
                $skipped['bundle'] = ($skipped['bundle'] ?? 0) + 1;

                continue;
            }

            $items = $product->has_variants ? ($byProduct->get($product->id)?->all() ?? []) : [$product];

            foreach ($items as $unit) {
                $offer = $this->offer($product, $unit, $book, $images[$product->id] ?? [], $values, $labels, $units, $skipped);

                if ($offer === null) {
                    continue;
                }

                $this->writer->write($xml, $offer);
                $categories[$product->category_id] = $product->category_id;
                $count++;
            }
        }

        return [$xml->outputMemory(), array_values($categories), $count];
    }

    /**
     * @param  list<array{path: string, value: ?int}>  $images
     * @param  array<int, list<array{type: string, value: string, id: int}>>  $values  option values by variant id, in axis order
     * @param  array<int, string>  $labels
     * @param  array<string, string>  $units
     * @param  array<string, int>  $skipped
     * @return array<string, mixed>|null
     */
    private function offer(
        Product $product,
        Product|ProductVariant $unit,
        PriceBook $book,
        array $images,
        array $values,
        array $labels,
        array $units,
        array &$skipped,
    ): ?array {
        $settings = app(MarketingSettings::class);
        $isVariant = $unit instanceof ProductVariant;
        $own = $isVariant ? ($values[$unit->id] ?? []) : [];
        $pictures = $this->pictures($images, array_column($own, 'id'), $isVariant);
        $actions = $this->availability->actionsForAccess($unit, $this->eligibility->accessSet());
        $price = $this->prices->resolve($unit, $this->eligibility->group(), 1, $book);
        $age = $this->ages->forProduct($product);
        $available = ($actions->canAddToCart || $actions->canReserve) && ! $actions->backorder && ! $actions->outOfStock;

        $reason = $product->price_on_request
            ? 'sales_mode'
            : $this->eligibility->skipReason($actions, $price->unitPrice, $age, $available, count($pictures));

        if ($reason !== null) {
            $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;

            return null;
        }

        $base = rtrim((string) config('app.url'), '/');
        $url = $base.route('product.show', $product->slug, false);
        $old = $price->oldPrice;
        $showOld = $old !== null && $old > $price->unitPrice
            // Integers only: a discount of 5 to 95 percent (FD-05).
            && ($old - $price->unitPrice) * 100 >= 5 * $old && ($old - $price->unitPrice) * 100 <= 95 * $old;
        $label = $isVariant ? ($labels[$unit->id] ?? '') : '';
        $params = [];

        foreach ($own as $value) {
            $params[] = ['name' => $value['type'], 'unit' => null, 'value' => $value['value']];
        }

        return [
            'id' => $isVariant ? $product->id.'v'.$unit->id : (string) $product->id,
            'group_id' => $isVariant ? (string) $product->id : null,
            'available' => $available,
            'name' => $label === '' ? $product->name : $product->name.', '.$label,
            'vendor' => (string) $product->brand,
            'vendorCode' => (string) $unit->sku,
            // BN-30: of a bundle only its own barcode; a product card has none.
            'barcode' => $isVariant ? Gtin::valid($unit->barcode) : null,
            'url' => $isVariant ? $url.'?variant='.$unit->id : $url,
            'price' => Money::toRubles($price->unitPrice),
            'oldprice' => $showOld ? Money::toRubles((int) $old) : null,
            'categoryId' => $product->category_id,
            'pictures' => array_map(fn (string $path): string => $this->pictureUrl($base, $path), array_slice($pictures, 0, YmlOfferWriter::MAX_PICTURES)),
            'delivery' => $settings->feed_delivery,
            'pickup' => $settings->feed_pickup,
            'description' => YmlOfferWriter::plain($product->description, YmlOfferWriter::DESCRIPTION_LIMIT)
                ?: YmlOfferWriter::plain($product->short_description, YmlOfferWriter::DESCRIPTION_LIMIT),
            'sales_notes' => (string) $settings->feed_sales_notes,
            'params' => [...$params, ...$this->params($product, $units)],
            'adult' => $age === AgeRestriction::Age18,
            'age' => $age?->minAge(),
            ...$this->measures($product, $unit),
        ];
    }

    /**
     * WD-07: `weight` in kilograms and `dimensions` («длина/ширина/высота», cm) of the packed unit, its own or the card's;
     * category and shop defaults are not published. Nothing while weight and dimensions are off.
     *
     * @return array{weight?: string, dimensions?: string}
     */
    private function measures(Product $product, Product|ProductVariant $unit): array
    {
        // Asked only for a unit that has values, so a shop without them reads nothing for this.
        if (($unit->weight_g ?? $product->weight_g ?? $unit->length_mm ?? $product->length_mm) === null
            || ! app(DeliveryFeatures::class)->dimensions()) {
            return [];
        }

        $measures = [];
        $weight = $unit->weight_g ?? $product->weight_g;

        if ($weight !== null) {
            $measures['weight'] = (string) Measure::kgFromGrams($weight);
        }

        foreach ([$unit, $product] as $owner) {
            if ($owner->length_mm !== null && $owner->width_mm !== null && $owner->height_mm !== null) {
                $measures['dimensions'] = implode('/', array_map(Measure::cmFromMm(...), [$owner->length_mm, $owner->width_mm, $owner->height_mm]));

                break;
            }
        }

        return $measures;
    }

    private function pictureUrl(string $base, string $path): string
    {
        $url = Storage::disk('public')->url($path);

        return preg_match('#^https?://#i', $url) === 1 ? $url : $base.'/'.ltrim($url, '/');
    }

    /**
     * Photos of an offer (FD-07, VR-11): of a variant first those of its option values (the colour), then the common ones.
     *
     * @param  list<array{path: string, value: ?int}>  $images
     * @param  list<int>  $valueIds
     * @return list<string>
     */
    private function pictures(array $images, array $valueIds, bool $isVariant): array
    {
        if (! $isVariant) {
            return array_column($images, 'path');
        }

        $own = array_values(array_filter($images, fn (array $image): bool => $image['value'] !== null && in_array($image['value'], $valueIds, true)));
        $common = array_values(array_filter($images, fn (array $image): bool => $image['value'] === null));

        return array_column([...$own, ...$common], 'path');
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array<int, list<array{path: string, value: ?int}>>
     */
    private function images(Collection $products): array
    {
        $rows = DB::table('product_images')
            ->whereIn('product_id', $products->modelKeys())
            ->orderBy('product_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['product_id', 'path_large', 'option_value_id']);

        $images = [];

        foreach ($rows as $row) {
            $id = (int) $row->product_id;

            // Cut in PHP: there are no window functions on MySQL 5.7.
            if (count($images[$id] ?? []) >= self::IMAGES_PER_PRODUCT) {
                continue;
            }

            $images[$id][] = ['path' => (string) $row->path_large, 'value' => $row->option_value_id !== null ? (int) $row->option_value_id : null];
        }

        return $images;
    }

    /**
     * Option values and labels («Цвет: красный, Размер: M») of the variants with one query.
     *
     * @param  Collection<int, ProductVariant>  $variants
     * @return array{0: array<int, list<array{type: string, value: string, id: int}>>, 1: array<int, string>}
     */
    private function optionValues(Collection $variants): array
    {
        if ($variants->isEmpty()) {
            return [[], []];
        }

        $rows = DB::table('product_variant_values as pvv')
            ->join('product_variants as pv', 'pv.id', '=', 'pvv.variant_id')
            ->join('option_types as ot', 'ot.id', '=', 'pvv.option_type_id')
            ->join('option_values as ov', 'ov.id', '=', 'pvv.option_value_id')
            ->join('product_options as po', function ($join): void {
                $join->on('po.product_id', '=', 'pv.product_id')->on('po.option_type_id', '=', 'pvv.option_type_id');
            })
            ->whereIn('pvv.variant_id', $variants->modelKeys())
            ->orderBy('pvv.variant_id')
            ->orderBy('po.sort_order')
            ->orderBy('ot.id')
            ->get(['pvv.variant_id', 'pvv.option_value_id', 'ot.name as type_name', 'ov.value as value_text']);

        $values = [];
        $pairs = [];

        foreach ($rows as $row) {
            $id = (int) $row->variant_id;
            $values[$id][] = ['type' => (string) $row->type_name, 'value' => (string) $row->value_text, 'id' => (int) $row->option_value_id];
            $pairs[$id][] = __('variants.label.pair', ['option' => $row->type_name, 'value' => $row->value_text]);
        }

        return [$values, array_map(fn (array $list): string => implode(__('variants.label.separator'), $list), $pairs)];
    }

    /**
     * Characteristics of the card as `param` elements (FD-05): the display JSON of the product, numbers with their unit
     * split off into the `unit` attribute.
     *
     * @param  array<string, string>  $units
     * @return list<array{name: string, unit: ?string, value: string}>
     */
    private function params(Product $product, array $units): array
    {
        $params = [];

        foreach (array_slice($product->specs(), 0, YmlOfferWriter::MAX_PARAMS) as $spec) {
            $unit = $units[$spec['name']] ?? null;
            $value = $spec['value'];

            if ($unit !== null && str_ends_with($value, ' '.$unit) && is_numeric($number = mb_substr($value, 0, -mb_strlen($unit) - 1))) {
                $value = $number;
            } else {
                $unit = null;
            }

            $params[] = ['name' => $spec['name'], 'unit' => $unit, 'value' => $value];
        }

        return $params;
    }

    /**
     * @return array<string, string>
     */
    private function numericUnits(): array
    {
        return Attribute::query()
            ->where('type', AttributeType::Number)
            ->whereNotNull('unit')
            ->pluck('unit', 'name')
            ->all();
    }

    private function assemble(string $path, string $run): void
    {
        [$head, $tail] = $this->envelope($this->usedCategories($run));
        $out = fopen($path, 'wb');
        $part = fopen(Storage::disk(self::DISK)->path($this->partPath($run)), 'rb');

        if ($out === false || $part === false) {
            throw new FeedException('Cannot open the feed files.');
        }

        try {
            if (fwrite($out, $head) === false || stream_copy_to_stream($part, $out) === false || fwrite($out, $tail) === false) {
                throw new FeedException('Cannot write the feed file.');
            }
        } finally {
            fclose($part);
            fclose($out);
        }
    }

    /**
     * The document around the offers, split where they go.
     *
     * @param  list<CategoryNode>  $categories
     * @return array{0: string, 1: string}
     */
    private function envelope(array $categories): array
    {
        $general = ShopName::get();
        $company = YmlOfferWriter::clean(app(MarketingSettings::class)->feed_company_name);

        if ($company === '') {
            // SF-72: the first line of the seller requisites, otherwise the shop name.
            $lines = preg_split('/\R/u', trim((string) app(LegalSettings::class)->seller_details)) ?: [''];
            $company = YmlOfferWriter::clean($lines[0]) ?: $general;
        }

        $marker = 'offers-marker';
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('yml_catalog');
        $xml->writeAttribute('date', now()->toRfc3339String());
        $xml->startElement('shop');
        $xml->writeElement('name', YmlOfferWriter::limit($general, 100));
        $xml->writeElement('company', YmlOfferWriter::limit($company, 100));
        $xml->writeElement('url', rtrim((string) config('app.url'), '/'));
        $xml->startElement('currencies');
        $xml->startElement('currency');
        $xml->writeAttribute('id', 'RUB');
        $xml->writeAttribute('rate', '1');
        $xml->endElement();
        $xml->endElement();
        $xml->startElement('categories');

        foreach ($categories as $category) {
            $xml->startElement('category');
            $xml->writeAttribute('id', (string) $category->id);

            if ($category->parentId !== null) {
                $xml->writeAttribute('parentId', (string) $category->parentId);
            }

            $xml->text(YmlOfferWriter::clean($category->name));
            $xml->endElement();
        }

        $xml->endElement();
        $xml->startElement('offers');
        $xml->text($marker);
        $xml->endElement();
        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();

        $parts = explode($marker, $xml->outputMemory());

        // The part already starts and ends on its own lines.
        return [$parts[0]."\n", $parts[1]];
    }

    /**
     * Categories with offers and their parents, in tree order (FD-04).
     *
     * @return list<CategoryNode>
     */
    private function usedCategories(string $run): array
    {
        $ids = [];
        $handle = fopen(Storage::disk(self::DISK)->path($this->categoriesPath($run)), 'rb');

        if ($handle !== false) {
            while (($line = fgets($handle)) !== false) {
                $id = (int) $line;

                if ($id > 0) {
                    $ids[$id] = true;
                }
            }

            fclose($handle);
        }

        foreach (array_keys($ids) as $id) {
            foreach ($this->tree->ancestors($id) as $ancestor) {
                $ids[$ancestor->id] = true;
            }
        }

        $ordered = [];
        $walk = function (CategoryNode $node) use (&$walk, &$ordered, $ids): void {
            if (isset($ids[$node->id])) {
                $ordered[] = $node;
            }

            foreach ($node->children as $child) {
                $walk($child);
            }
        };

        foreach ($this->tree->roots() as $root) {
            $walk($root);
        }

        return $ordered;
    }

    /**
     * A streaming parse of the whole file: DOM or SimpleXML of tens of megabytes would not fit the memory limit.
     */
    private function check(string $path): void
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader;

        try {
            if (! $reader->open($path)) {
                throw new FeedException('Cannot open the built feed.');
            }

            $root = null;

            while ($reader->read()) {
                if ($root === null && $reader->nodeType === XMLReader::ELEMENT) {
                    $root = $reader->name;
                }
            }

            $error = libxml_get_errors()[0] ?? null;

            if ($error !== null || $root !== 'yml_catalog') {
                throw new FeedException('The built feed is not valid XML'.($error !== null ? ': '.trim($error->message).' (line '.$error->line.')' : '.'));
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
