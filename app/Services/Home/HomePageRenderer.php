<?php

declare(strict_types=1);

namespace App\Services\Home;

use App\Enums\BlockPlace;
use App\Enums\StorefrontSection;
use App\Models\Product;
use App\Services\Access\ViewerContext;
use App\Services\Blocks\BlockRenderer;
use App\Services\Blocks\FaqItems;
use App\Services\Catalog\CatalogVersion;
use App\Services\Catalog\CategoryTree;
use App\Services\Catalog\ProductPresenter;
use App\Services\Pricing\ContractPrices;
use App\Services\Themes\ActiveTheme;
use App\Services\Themes\BlockExtras;
use App\Settings\AppearanceSettings;
use App\Settings\HomePageSettings;
use Illuminate\Support\Facades\Cache;

/**
 * Renders the home page blocks (5.2, D-054). Only visible blocks are rendered, in their saved order.
 * Without any renderable block the page shows the root categories and the 12 latest products.
 *
 * The HTML is cached for 10 minutes per customer group under `home:{group}:{catalog_version}:{theme}` ({@see cacheKey()}, CG-19);
 * the {@see HomePageServiceProvider} listeners move the catalog version on, which retires every group's copy. Product cards contain plain POST forms with a CSRF token (NF-02), which is per session:
 * the token is swapped for a placeholder before caching and filled in for the current session on every
 * {@see render()}, so the cached markup never serves a foreign or stale token.
 */
final class HomePageRenderer
{
    public const CACHE_KEY = 'home';

    public const CACHE_TTL = 600;

    public const FALLBACK_PRODUCTS = 12;

    public function __construct(
        private readonly HomePageSettings $settings,
        private readonly CategoryTree $tree,
        private readonly ProductPresenter $presenter,
        private readonly AppearanceSettings $appearance,
        private readonly ViewerContext $viewer,
        private readonly BlockRenderer $blocks,
    ) {}

    public function render(): string
    {
        return $this->page()['html'];
    }

    /**
     * The page HTML, the images worth preloading in `<head>` (the first banner / slide, NF-03) and the questions of
     * the FAQ blocks (PB-14). All are cached together, so they always match the markup.
     *
     * @return array{html: string, preload: list<array{href: string, srcset: string, sizes: string, media: string|null}>, faq: list<array{question: string, answer: string}>}
     */
    public function page(): array
    {
        // TH-30: a staff theme preview is rendered fresh and never stored.
        if (app(ActiveTheme::class)->isPreview()) {
            $cached = $this->build();
        } else {
            $key = self::cacheKey();
            $cached = Cache::get($key);

            if (! is_array($cached) || ! is_string($cached['html'] ?? null) || ! is_array($cached['preload'] ?? null) || ! is_array($cached['faq'] ?? null)) {
                $cached = $this->build();
                Cache::put($key, $cached, self::CACHE_TTL);
            }
        }

        return [
            'html' => $this->blocks->restore($cached['html']),
            'preload' => $cached['preload'],
            'faq' => $cached['faq'],
        ];
    }

    /**
     * Cache key of the home page of the current viewer's group (CG-19): `home:{group}:{catalog_version}:{theme}`.
     */
    public static function cacheKey(): string
    {
        // TH-12: the theme and its overrides are part of the key (variants of the first screen change the markup).
        $viewer = app(ViewerContext::class);

        // CP-05: a viewer with a price list has a fragment of their own.
        return self::CACHE_KEY.':'.$viewer->access()->cacheKey().':'.CatalogVersion::current().':'.app(ActiveTheme::class)->cacheKey()
            .app(ContractPrices::class)->cacheSuffix($viewer->group());
    }

    /**
     * Retires the cached home page of every group (and every other cache keyed by the catalog version).
     */
    public static function forget(): void
    {
        CatalogVersion::bump();
    }

    /**
     * @return array{html: string, preload: list<array{href: string, srcset: string, sizes: string, media: string|null}>, faq: list<array{question: string, answer: string}>}
     */
    private function build(): array
    {
        $parts = [];
        $preload = [];
        $faq = [];

        $blocks = $this->blocks->visibleBlocks(BlockPlace::Home, (array) $this->settings->blocks);
        // TH-12, G3: a banner / slider followed by the categories block becomes one bento grid.
        $bento = BlockExtras::hero(app(ActiveTheme::class)->current()) === 'G3';

        for ($i = 0; $i < count($blocks); $i++) {
            $block = $blocks[$i];
            $data = $this->blocks->data($block['type'], $block['data'], $parts === []);

            if ($data === null) {
                continue;
            }

            if ($parts === []) {
                $preload = $this->blocks->preloadFor($block['type'], $data);
            }

            $faq = FaqItems::collect($data['faq'] ?? [], $faq);
            $view = 'storefront.home.blocks.'.$block['type'];
            $next = $bento && in_array($block['type'], ['banner', 'slider'], true) && ($blocks[$i + 1]['type'] ?? null) === 'categories'
                ? $this->blocks->data('categories', $blocks[$i + 1]['data'], false)
                : null;

            if ($next !== null) {
                $data = [...$data, ...$next, 'inner' => $block['type']];
                $view = 'storefront.home.blocks.bento';
                $i++;
            }

            $parts[] = view($view, $data)->render();
        }

        if ($parts === []) {
            $parts = $this->fallback();
        }

        return [
            'html' => $this->blocks->protect(implode("\n", $parts)),
            'preload' => $preload,
            'faq' => $faq,
        ];
    }

    /**
     * Root categories and the latest products (nothing configured).
     *
     * @return list<string>
     */
    private function fallback(): array
    {
        $parts = [];

        if (! $this->viewer->access()->allowsSection(StorefrontSection::Catalog)) {
            return [];
        }

        $tiles = $this->blocks->tiles($this->tree->roots());

        if ($tiles !== []) {
            $parts[] = view('storefront.home.blocks.categories', ['title' => __('storefront.catalog.categories'), 'tiles' => $tiles])->render();
        }

        $products = Product::query()->storefront()->with('mainImage')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::FALLBACK_PRODUCTS)->get();

        if ($products->isNotEmpty()) {
            $parts[] = view('storefront.home.blocks.products', [
                'title' => __('home.storefront.latest'),
                'cards' => $this->presenter->many($products, false),
                'first' => $parts === [],
                'columns' => $this->appearance->grid_columns === 3 ? 3 : 4,
                'allUrl' => route('catalog.index', [], false),
            ])->render();
        }

        return $parts;
    }
}
