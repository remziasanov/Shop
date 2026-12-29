<?php

declare(strict_types=1);

namespace App\Services\Blocks;

use App\Enums\BlockPlace;
use App\Enums\StorefrontSection;
use App\Models\Product;
use App\Services\Access\ViewerContext;
use App\Services\Blog\Contracts\BlogPosts;
use App\Services\Catalog\CatalogFilters;
use App\Services\Catalog\CatalogVersion;
use App\Services\Catalog\CategoryNode;
use App\Services\Catalog\CategoryTree;
use App\Services\Catalog\ProductPresenter;
use App\Services\Collections\Contracts\CollectionScope;
use App\Services\Content\HtmlSanitizer;
use App\Services\Home\HomeImages;
use App\Services\Home\HomeLink;
use App\Services\Home\HomePageRenderer;
use App\Services\Media\ImageProcessor;
use App\Services\Pricing\ContractPrices;
use App\Services\Pricing\GroupPriceSql;
use App\Services\Themes\ActiveTheme;
use App\Settings\AppearanceSettings;
use App\Settings\ContentSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * The one renderer of page blocks (PB-01): data, views `storefront.home.blocks.*`, access rules and, for pages,
 * categories and the other owners, the cache. The home page calls it from {@see HomePageRenderer},
 * which adds what only the home page does (bento grid, fallback).
 *
 * Owner blocks are cached for 10 minutes under `blocks:{place}:{id}:{group}:{catalog_version}:{theme}` (PB-05). Product
 * cards contain POST forms with a CSRF token, which is per session: the token is swapped for a placeholder before
 * caching ({@see protect()}) and filled in on every request ({@see restore()}).
 */
final class BlockRenderer
{
    public const CACHE_TTL = 600;

    private const CSRF_PLACEHOLDER = '__HOME_CSRF_TOKEN__';

    public function __construct(
        private readonly CategoryTree $tree,
        private readonly ProductPresenter $presenter,
        private readonly AppearanceSettings $appearance,
        private readonly HtmlSanitizer $sanitizer,
        private readonly ViewerContext $viewer,
        private readonly BlogPosts $blogPosts,
        private readonly CollectionScope $collectionScope,
    ) {}

    /**
     * The blocks of one owner; an owner without blocks costs nothing.
     *
     * @param  array<int|string, mixed>|null  $blocks
     * @param  bool  $first  the blocks open the page: the first image is eager and preloaded
     * @param  bool  $fresh  render without the cache (the staff preview of a draft, BL-12)
     * @return array{html: string, preload: list<array{href: string, srcset: string, sizes: string, media: string|null}>, faq: list<array{question: string, answer: string}>}
     */
    public function place(BlockPlace $place, int $ownerId, ?array $blocks, bool $first = false, bool $fresh = false): array
    {
        if ($blocks === null || $blocks === []) {
            return ['html' => '', 'preload' => [], 'faq' => []];
        }

        // TH-30: a staff theme preview is rendered fresh and never stored.
        if ($fresh || app(ActiveTheme::class)->isPreview()) {
            $cached = $this->build($place, $blocks, $first);
        } else {
            $key = implode(':', ['blocks', $place->value, $ownerId, $this->viewer->access()->cacheKey(), CatalogVersion::current(), app(ActiveTheme::class)->cacheKey()])
                .app(ContractPrices::class)->cacheSuffix($this->viewer->group());
            $cached = Cache::get($key);

            if (! is_array($cached) || ! is_string($cached['html'] ?? null) || ! is_array($cached['preload'] ?? null) || ! is_array($cached['faq'] ?? null)) {
                $cached = $this->build($place, $blocks, $first);
                Cache::put($key, $cached, self::CACHE_TTL);
            }
        }

        $cached['html'] = $this->restore($cached['html']);

        return $cached;
    }

    /** Swap the session's CSRF token for a placeholder before caching. */
    public function protect(string $html): string
    {
        $token = (string) csrf_token();

        return $token !== '' ? str_replace($token, self::CSRF_PLACEHOLDER, $html) : $html;
    }

    /** Fill in the current session's CSRF token. */
    public function restore(string $html): string
    {
        return str_replace(self::CSRF_PLACEHOLDER, (string) csrf_token(), $html);
    }

    /**
     * The blocks shown in a place: of its types and not hidden, in the saved order.
     *
     * @param  array<int|string, mixed>  $stored
     * @return list<array{type: string, data: array<string, mixed>}>
     */
    public function visibleBlocks(BlockPlace $place, array $stored): array
    {
        $blocks = [];

        foreach ($stored as $block) {
            if (! is_array($block)) {
                continue;
            }

            $type = $block['type'] ?? null;
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];

            if (is_string($type) && $place->allows($type) && ($data['visible'] ?? true)) {
                $blocks[] = ['type' => $type, 'data' => $data];
            }
        }

        return $blocks;
    }

    /**
     * @param  array<int|string, mixed>  $blocks
     * @return array{html: string, preload: list<array{href: string, srcset: string, sizes: string, media: string|null}>, faq: list<array{question: string, answer: string}>}
     */
    private function build(BlockPlace $place, array $blocks, bool $first): array
    {
        $parts = [];
        $preload = [];
        $faq = [];

        foreach ($this->visibleBlocks($place, $blocks) as $block) {
            $opens = $first && $parts === [];
            $data = $this->data($block['type'], $block['data'], $opens);

            if ($data === null) {
                continue;
            }

            if ($opens) {
                $preload = $this->preloadFor($block['type'], $data);
            }

            $faq = FaqItems::collect($data['faq'] ?? [], $faq);
            $parts[] = view('storefront.home.blocks.'.$block['type'], $data)->render();
        }

        return ['html' => $this->protect(implode("\n", $parts)), 'preload' => $preload, 'faq' => $faq];
    }

    /**
     * Preload links for the first image of a banner / slider that opens the page (it is the LCP element).
     *
     * @param  array<string, mixed>  $data  view data of the block
     * @return list<array{href: string, srcset: string, sizes: string, media: string|null}>
     */
    public function preloadFor(string $type, array $data): array
    {
        $slide = match ($type) {
            'banner', 'image' => $data['slide'] ?? null,
            'slider' => is_array($data['slides'] ?? null) ? ($data['slides'][0] ?? null) : null,
            default => null,
        };

        if (! is_array($slide) || ! is_string($slide['src'] ?? null) || ! is_string($slide['srcset'] ?? null)) {
            return [];
        }

        $desktopSizes = '(min-width: 1280px) 1216px, 100vw';

        if (is_string($slide['mobileSrcset'] ?? null)) {
            $mobile = explode(' ', trim(explode(',', $slide['mobileSrcset'])[0]))[0];

            return [
                ['href' => $mobile, 'srcset' => $slide['mobileSrcset'], 'sizes' => '100vw', 'media' => '(max-width: 767px)'],
                ['href' => $slide['src'], 'srcset' => $slide['srcset'], 'sizes' => $desktopSizes, 'media' => '(min-width: 768px)'],
            ];
        }

        return [['href' => $slide['src'], 'srcset' => $slide['srcset'], 'sizes' => $desktopSizes, 'media' => null]];
    }

    /**
     * View data of one block, or null when it has nothing to show (or the viewer may not see it).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    public function data(string $type, array $data, bool $first): ?array
    {
        return match ($type) {
            'banner' => $this->banner($data, $first),
            'slider' => $this->slider($data, $first),
            'categories' => $this->categories($data),
            'products' => $this->products($data, $first),
            'text' => $this->text($data),
            'advantages' => $this->advantages($data),
            'image' => $this->image($data, $first),
            'faq' => $this->faq($data),
            'posts' => $this->posts($data),
            'collections' => $this->collections($data),
            default => $this->html($data),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function banner(array $data, bool $first): ?array
    {
        $slide = $this->slide($data);

        return $slide === null ? null : ['slide' => $slide, 'first' => $first];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function slider(array $data, bool $first): ?array
    {
        $slides = [];

        foreach (is_array($data['slides'] ?? null) ? $data['slides'] : [] as $slide) {
            $slide = is_array($slide) ? $this->slide($slide) : null;

            if ($slide !== null) {
                $slides[] = $slide;
            }
        }

        if ($slides === []) {
            return null;
        }

        return [
            'slides' => $slides,
            'first' => $first,
            'autoplay' => (bool) ($data['autoplay'] ?? true),
            'pauseButton' => $this->appearance->a11y_slider_pause,
            'interval' => max(2, min(60, (int) ($data['interval'] ?? 5))) * 1000,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function slide(array $data): ?array
    {
        $image = HomeImages::normalize($data['image'] ?? null);

        if ($image === null) {
            return null;
        }

        $mobile = HomeImages::normalize($data['image_mobile'] ?? null);
        $buttonUrl = HomeLink::clean($data['button_link'] ?? null);
        $buttonText = $this->string($data['button_text'] ?? null);

        $title = $this->string($data['title'] ?? null);

        return [
            'title' => $title,
            'alt' => $this->string($data['image_alt'] ?? null) ?? $title ?? '',
            'subtitle' => $this->string($data['subtitle'] ?? null),
            'src' => $this->url($image['large']),
            'srcset' => $this->srcset($image),
            'width' => $image['width'],
            'height' => $image['height'],
            'mobileSrcset' => $mobile !== null ? $this->srcset($mobile) : null,
            'buttonText' => $buttonUrl !== null ? $buttonText : null,
            'url' => $buttonUrl,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function categories(array $data): ?array
    {
        if (! $this->viewer->access()->allowsSection(StorefrontSection::Catalog)) {
            return null;
        }

        $max = max(1, min(24, (int) ($data['max_count'] ?? 8)));

        if (($data['mode'] ?? 'auto') === 'selected') {
            $nodes = [];

            foreach ((array) ($data['categories'] ?? []) as $id) {
                $node = $this->tree->node((int) $id);

                if ($node !== null) {
                    $nodes[] = $node;
                }
            }
        } else {
            $nodes = $this->tree->roots();
        }

        $tiles = array_slice($this->tiles($nodes), 0, $max);

        return $tiles === [] ? null : ['title' => $this->string($data['title'] ?? null), 'tiles' => $tiles];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function products(array $data, bool $first): ?array
    {
        $access = $this->viewer->access();
        $source = is_string($data['source'] ?? null) ? $data['source'] : 'hits';

        // CG-04: product links need the catalog; hits / new need «featured», discounts need «promotions» and prices.
        $allowed = $access->allowsSection(StorefrontSection::Catalog) && match ($source) {
            'new' => $access->allowsSection(StorefrontSection::Featured),
            'discounted' => $access->allowsSection(StorefrontSection::Promotions) && $access->showsPrices(),
            'category', 'manual', 'collection' => true,
            default => $access->allowsSection(StorefrontSection::Featured),
        };

        if (! $allowed) {
            return null;
        }

        $limit = max(1, min(24, (int) ($data['limit'] ?? 8)));
        $sort = is_string($data['sort'] ?? null) ? $data['sort'] : 'default';

        $query = Product::query()->storefront()->with('mainImage');
        $manualOrder = [];

        switch ($source) {
            case 'new':
                $query->where('is_new', true);
                break;
            case 'discounted':
                // GP-09: the old price is the viewer's own.
                $query->whereRaw('('.GroupPriceSql::oldPrice($this->viewerGroupId()).') IS NOT NULL');
                break;
            case 'category':
                $categoryId = (int) ($data['category_id'] ?? 0);
                $query->whereIn('category_id', $this->tree->descendantIds($categoryId));
                break;
            case 'manual':
                $manualOrder = array_values(array_unique(array_map('intval', (array) ($data['product_ids'] ?? []))));
                $query->whereIn('id', $manualOrder);
                break;
            case 'collection':
                $collectionId = (int) ($data['collection_id'] ?? 0);

                // PB-03: nothing while collections are off or the collection is not available to the viewer.
                if (! $this->content()->collections_enabled || ! $this->collectionScope->apply($query, $collectionId)) {
                    return null;
                }

                break;
            default:
                $source = 'hits';
                $query->where('is_featured', true);
        }

        if ($source === 'collection' && $sort === 'default') {
            $this->collectionScope->orderByDefault($query, (int) ($data['collection_id'] ?? 0));
        } else {
            $this->sort($query, $sort, $source === 'manual');
        }

        $products = $query->limit($source === 'manual' ? max(count($manualOrder), 1) : $limit)->get();

        if ($source === 'manual' && $sort === 'default') {
            $products = $products->sortBy(fn (Product $product): int|false => array_search($product->id, $manualOrder, true))->values();
        }

        if ($source === 'manual') {
            $products = $products->take($limit)->values();
        }

        if ($products->isEmpty()) {
            return null;
        }

        return [
            'title' => $this->string($data['title'] ?? null),
            'cards' => $this->presenter->many($products, false),
            'first' => $first,
            'columns' => $this->appearance->grid_columns === 3 ? 3 : 4,
            'allUrl' => ($data['show_all'] ?? true) ? $this->allUrl($source, (int) ($data['category_id'] ?? 0), (int) ($data['collection_id'] ?? 0)) : null,
        ];
    }

    /**
     * @param  Builder<Product>  $query
     */
    private function sort(Builder $query, string $sort, bool $manual): void
    {
        match ($sort) {
            'price_asc' => $query->orderByRaw(GroupPriceSql::price($this->viewerGroupId()).' asc')->orderBy('id'),
            'price_desc' => $query->orderByRaw(GroupPriceSql::price($this->viewerGroupId()).' desc')->orderBy('id'),
            'new' => $query->orderByDesc('is_new')->orderByDesc('created_at')->orderByDesc('id'),
            default => $manual ? $query->orderBy('id') : $query->orderBy('sort_order')->orderByDesc('created_at')->orderByDesc('id'),
        };
    }

    /**
     * The viewer's group for price sorting (GP-08); null for a group that is not stored.
     */
    private function viewerGroupId(): ?int
    {
        $group = app(ViewerContext::class)->group();

        return $group->exists ? $group->id : null;
    }

    /**
     * «Смотреть все» target by the product source.
     */
    private function allUrl(string $source, int $categoryId, int $collectionId): ?string
    {
        $flag = static fn (string $flag): string => route('catalog.index', ['flags' => [$flag]], false);

        return match ($source) {
            'hits' => $flag(CatalogFilters::FLAG_HIT),
            'new' => $flag(CatalogFilters::FLAG_NEW),
            'discounted' => $flag(CatalogFilters::FLAG_SALE),
            'collection' => $this->collectionScope->url($collectionId),
            'category' => ($node = $this->tree->node($categoryId)) !== null ? route('catalog.category', $node->slug, false) : null,
            default => route('catalog.index', [], false),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function text(array $data): ?array
    {
        $content = $this->sanitizer->sanitize(is_string($data['content'] ?? null) ? $data['content'] : '');

        return $content === '' ? null : ['title' => $this->string($data['title'] ?? null), 'content' => $content];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function advantages(array $data): ?array
    {
        $items = [];

        foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $item) {
            if (is_array($item) && ($title = $this->string($item['title'] ?? null)) !== null) {
                $items[] = [
                    'icon' => is_string($item['icon'] ?? null) ? $item['icon'] : 'star',
                    'title' => $title,
                    'text' => $this->string($item['text'] ?? null),
                ];
            }
        }

        return $items === [] ? null : ['items' => $items];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function html(array $data): ?array
    {
        $html = is_string($data['html'] ?? null) ? $data['html'] : '';

        return trim($html) === '' ? null : ['html' => $html];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function image(array $data, bool $first): ?array
    {
        $slide = $this->slide(['image' => $data['image'] ?? null, 'image_alt' => $data['image_alt'] ?? null]);

        if ($slide === null) {
            return null;
        }

        return [
            'slide' => $slide,
            'first' => $first,
            'caption' => $this->string($data['caption'] ?? null),
            'url' => HomeLink::clean($data['link'] ?? null),
        ];
    }

    /**
     * PB-11: questions with sanitized answers. `faq` carries them for the FAQPage markup (PB-14).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function faq(array $data): ?array
    {
        $items = [];

        foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $item) {
            $question = is_array($item) ? $this->string($item['question'] ?? null) : null;
            $answer = is_array($item) && is_string($item['answer'] ?? null) ? $this->sanitizer->sanitize($item['answer']) : '';

            if ($question !== null && $answer !== '') {
                $items[] = ['question' => $question, 'answer' => $answer];
            }
        }

        if ($items === []) {
            return null;
        }

        return [
            'title' => $this->string($data['title'] ?? null) ?? __('blocks.storefront.faq_title'),
            'items' => $items,
            'openFirst' => (bool) ($data['open_first'] ?? false),
            'faq' => ($data['json_ld'] ?? true) ? $items : [],
        ];
    }

    /**
     * BL-14: nothing, and no query, while the blog is off.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function posts(array $data): ?array
    {
        if (! $this->content()->blog_enabled) {
            return null;
        }

        $rubricId = (int) ($data['rubric_id'] ?? 0) ?: null;
        $count = (int) ($data['count'] ?? 3);
        $cards = $this->blogPosts->latest($rubricId, in_array($count, [3, 6, 9], true) ? $count : 3);

        if ($cards === []) {
            return null;
        }

        return [
            'title' => $this->string($data['title'] ?? null),
            'cards' => $cards,
            'allUrl' => ($data['show_all'] ?? true) ? $this->blogPosts->indexUrl($rubricId) : null,
        ];
    }

    /**
     * PB-03, PB-09: nothing while collections are off or the group has no catalog.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function collections(array $data): ?array
    {
        if (! $this->content()->collections_enabled || ! $this->viewer->access()->allowsSection(StorefrontSection::Catalog)) {
            return null;
        }

        $ids = ($data['mode'] ?? 'all') === 'selected' ? array_values(array_map('intval', (array) ($data['collection_ids'] ?? []))) : null;
        $tiles = $ids === [] ? [] : $this->collectionScope->tiles($ids, BlockSchema::COLLECTION_TILES);

        if ($tiles === []) {
            return null;
        }

        return [
            'title' => $this->string($data['title'] ?? null),
            'tiles' => $tiles,
            'allUrl' => ($data['show_all'] ?? true) ? $this->collectionScope->indexUrl() : null,
        ];
    }

    private function content(): ContentSettings
    {
        return app(ContentSettings::class);
    }

    /**
     * Category tiles of the active, visible categories (as on the catalog page).
     *
     * @param  list<CategoryNode>  $nodes
     * @return list<array{name: string, url: string, image: string|null, count: int}>
     */
    public function tiles(array $nodes): array
    {
        $counts = null;
        $tiles = [];
        $access = $this->viewer->access();

        foreach ($nodes as $node) {
            if (! $node->isActive || ! $this->tree->isVisible($node->id) || ! $access->canSeeCategory($node->id)) {
                continue;
            }

            $counts ??= $this->tree->productCountsWithDescendants(true, $access);
            $tiles[] = [
                'name' => $node->name,
                'url' => route('catalog.category', $node->slug, false),
                'image' => $node->imagePath !== null ? $this->url($node->imagePath) : null,
                'count' => $counts[$node->id] ?? 0,
            ];
        }

        return $tiles;
    }

    /**
     * @param  array{large: string, small: string, width: int, height: int}  $image
     */
    private function srcset(array $image): string
    {
        $small = min($image['width'], ImageProcessor::BANNER_SMALL);

        return $small < $image['width']
            ? $this->url($image['small']).' '.$small.'w, '.$this->url($image['large']).' '.$image['width'].'w'
            : $this->url($image['large']).' '.$image['width'].'w';
    }

    private function url(string $path): string
    {
        return Storage::disk('public')->url($path);
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
