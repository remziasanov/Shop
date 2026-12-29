<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Models\BlogPost;
use App\Models\Category;
use App\Models\Collection;
use App\Models\Product;
use App\Services\Access\ViewerContext;
use App\Services\Catalog\ProductView;
use App\Services\Feeds\Gtin;
use App\Services\Reviews\ReviewListing;
use App\Services\Reviews\ReviewRating;
use App\Services\Variants\VariantPickerData;
use App\Settings\ContentSettings;
use App\Settings\GeneralSettings;
use App\Settings\ReviewSettings;
use App\Settings\SeoSettings;
use App\Support\Money;
use App\Support\TelegramMode;
use Closure;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Builds {@see SeoMeta} for storefront pages (SF-81, SF-83): manual meta values win, otherwise the templates of
 * SeoSettings with the placeholders {name}, {price}, {category}, {shop} (plus {brand}, {sku}, {short_description}; category templates also get {filters}, the selected
 * characteristic values, FL-14).
 */
final class SeoBuilder
{
    private const DESCRIPTION_LIMIT = 300;

    private const MAX_VARIANT_OFFERS = 50;

    public function __construct(
        private readonly SeoSettings $seo,
        private readonly GeneralSettings $general,
    ) {}

    /**
     * For HomeController: `SeoBuilder::forHome()`.
     */
    public static function forHome(): SeoMeta
    {
        return app(self::class)->home();
    }

    public function home(): SeoMeta
    {
        $shop = $this->shop();
        $title = $this->text($this->seo->home_title);

        if ($title === '') {
            $tagline = $this->text($this->general->tagline);
            $title = $tagline !== '' ? $shop.' — '.$tagline : $shop;
        }

        $description = $this->text($this->seo->home_description) ?: $this->text($this->general->tagline);
        $url = route('home');

        return new SeoMeta(
            title: $title,
            description: $description,
            canonical: $url,
            ogImage: $this->defaultImage(),
            ogUrl: $url,
            jsonLd: [
                array_filter([
                    '@context' => 'https://schema.org',
                    '@type' => 'Organization',
                    'name' => $shop,
                    'url' => $url,
                    'logo' => $this->general->logo ? $this->absolute(Storage::disk('public')->url($this->general->logo)) : null,
                ]),
                [
                    '@context' => 'https://schema.org',
                    '@type' => 'WebSite',
                    'name' => $shop,
                    'url' => $url,
                ],
            ],
        );
    }

    /**
     * @param  list<array{name: string, url: string|null}>  $breadcrumbs
     */
    public function catalog(array $breadcrumbs, string $canonical): SeoMeta
    {
        return $this->simple(__('storefront.catalog.title'), '', $canonical, $breadcrumbs);
    }

    /**
     * @param  list<array{name: string, url: string|null}>  $breadcrumbs
     */
    public function category(Category $category, array $breadcrumbs, string $canonical, ?string $filters = null): SeoMeta
    {
        $filters = $filters !== null ? trim($filters) : '';
        $values = ['name' => $category->name, 'category' => $category->name, 'price' => '', 'brand' => '', 'sku' => '', 'short_description' => '', 'filters' => $filters];

        $manualTitle = $this->text($category->meta_title);
        $titleTemplate = $this->seo->category_title_template;

        if ($filters !== '' && $manualTitle === '' && ! str_contains($titleTemplate, '{filters}')) {
            // FL-14 (б): the page title is «{категория} — {значение}» even when the template knows no {filters}.
            $values['name'] = $values['category'] = $category->name.' — '.$filters;
        }

        $title = ($manualTitle !== '' && $filters !== '' ? $manualTitle.' — '.$filters : $manualTitle)
            ?: $this->fill($titleTemplate, $values)
            ?: $category->name.' — '.$this->shop();
        $description = $this->text($category->meta_description)
            ?: $this->fill($this->seo->category_description_template, $values)
            ?: $this->excerpt($category->description);

        $image = $category->image_path ? $this->absolute(Storage::disk('public')->url($category->image_path)) : $this->defaultImage();

        return new SeoMeta(
            title: $title,
            description: Str::limit($description, self::DESCRIPTION_LIMIT, '…'),
            canonical: $canonical,
            ogImage: $image,
            ogUrl: $canonical,
            jsonLd: $this->breadcrumbList($breadcrumbs, $canonical),
        );
    }

    /**
     * @param  list<array{name: string, url: string|null}>  $breadcrumbs
     */
    public function product(Product $product, ProductView $view, array $breadcrumbs, ?VariantPickerData $variants = null): SeoMeta
    {
        $category = $product->relationLoaded('category') ? $product->category->name : '';
        // CP-05: a contract price never reaches the meta tags or the structured data.
        $contract = $view->contract || ($variants !== null && array_filter($variants->variants, fn (array $record): bool => ! empty($record['cp'])) !== []);
        $price = $product->price_on_request || $view->priceHidden || $contract ? '' : Money::format($this->viewerPrice($product, $view, $variants));
        $values = [
            'name' => $product->name,
            'category' => $category,
            'price' => $price,
            'brand' => (string) $product->brand,
            'sku' => (string) $product->sku,
            'short_description' => $this->excerpt($product->short_description),
        ];

        $title = $this->text($product->meta_title)
            ?: $this->fill($this->seo->product_title_template, $values)
            ?: $product->name.' — '.$this->shop();
        $description = $this->text($product->meta_description)
            ?: $this->fill($this->seo->product_description_template, $values)
            ?: $this->excerpt($product->short_description ?: $product->description);

        $url = route('product.show', $product->slug);
        $images = [];

        foreach ($product->images as $image) {
            $images[] = $this->absolute($image->urlLarge());
        }

        return new SeoMeta(
            title: $title,
            description: Str::limit($description, self::DESCRIPTION_LIMIT, '…'),
            canonical: $url,
            ogType: 'product',
            ogImage: $images[0] ?? $this->defaultImage(),
            ogUrl: $url,
            jsonLd: [
                $this->productJsonLd($product, $view, $url, $description, $images, $variants) + $this->ratingJsonLd($product),
                ...$this->breadcrumbList($breadcrumbs, $url),
            ],
        );
    }

    /**
     * SF-22: search results are not indexed and have no canonical.
     */
    public function search(string $term): SeoMeta
    {
        $title = $term !== '' ? __('storefront.search.results_for', ['term' => $term]) : __('storefront.search.title');

        return new SeoMeta(
            title: $title.' — '.$this->shop(),
            robots: 'noindex,follow',
            ogImage: $this->defaultImage(),
        );
    }

    /**
     * Static page: the manual meta values or the page title and a text excerpt.
     *
     * @param  list<array{name: string, url: string|null}>  $breadcrumbs
     */
    public function page(string $title, ?string $metaTitle, ?string $metaDescription, ?string $content, string $url, array $breadcrumbs = []): SeoMeta
    {
        return new SeoMeta(
            title: $this->text($metaTitle) ?: $title.' — '.$this->shop(),
            description: $this->text($metaDescription) ?: Str::limit($this->excerpt($content), 160),
            canonical: $url,
            ogImage: $this->defaultImage(),
            ogUrl: $url,
            jsonLd: $this->breadcrumbList($breadcrumbs, $url),
        );
    }

    /**
     * CL-17: meta of a collection page; `$page` > 1 is named in the title.
     *
     * @param  list<array{name: string, url: string|null}>  $breadcrumbs
     */
    public function collection(Collection $collection, string $canonical, array $breadcrumbs, int $page = 1, ?string $image = null): SeoMeta
    {
        $title = $this->text($collection->meta_title) ?: $collection->name.' — '.$this->shop();
        $description = $this->text($collection->meta_description)
            ?: $this->text($collection->summary)
            ?: Str::limit($this->excerpt($collection->description), 160);

        return new SeoMeta(
            title: $page > 1 ? $title.' — '.__('collections.seo.page', ['page' => $page]) : $title,
            description: Str::limit($description, self::DESCRIPTION_LIMIT, '…'),
            canonical: $canonical,
            ogImage: $image !== null ? $this->absolute($image) : $this->defaultImage(),
            ogUrl: $canonical,
            jsonLd: $this->breadcrumbList($breadcrumbs, $canonical),
        );
    }

    /**
     * CL-17: meta of the list of collections.
     *
     * @param  list<array{name: string, url: string|null}>  $breadcrumbs
     */
    public function collectionList(string $heading, ?string $metaTitle, ?string $metaDescription, string $canonical, array $breadcrumbs, int $page = 1): SeoMeta
    {
        $title = $this->text($metaTitle) ?: $heading.' — '.$this->shop();

        return new SeoMeta(
            title: $page > 1 ? $title.' — '.__('collections.seo.page', ['page' => $page]) : $title,
            description: $this->text($metaDescription),
            canonical: $canonical,
            ogImage: $this->defaultImage(),
            ogUrl: $canonical,
            jsonLd: $this->breadcrumbList($breadcrumbs, $canonical),
        );
    }

    /**
     * CL-18: `CollectionPage` with an `ItemList` of the products of the current page: names and addresses only, no
     * prices, availability or ratings. The products are the ones already loaded for the listing, no query.
     *
     * @param  int  $total  products of the collection for a guest
     * @param  int  $offset  products on the previous pages
     * @param  list<Product>  $products
     */
    public function withItemList(SeoMeta $meta, string $name, int $total, int $offset, array $products): SeoMeta
    {
        if (TelegramMode::active()) {
            return $meta;
        }

        $items = [];

        foreach (array_slice($products, 0, 30) as $index => $product) {
            $items[] = [
                '@type' => 'ListItem',
                'position' => $offset + $index + 1,
                'url' => route('product.show', $product->slug),
                'name' => $product->name,
            ];
        }

        $page = array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'CollectionPage',
            'name' => $name,
            'description' => $meta->description !== '' ? $meta->description : null,
            'url' => $meta->canonical,
            'mainEntity' => ['@type' => 'ItemList', 'numberOfItems' => $total, 'itemListElement' => $items],
        ], fn (mixed $value): bool => $value !== null);

        return new SeoMeta($meta->title, $meta->description, $meta->canonical, $meta->robots, $meta->ogType, $meta->ogTitle, $meta->ogDescription, $meta->ogImage, $meta->ogUrl, [...$meta->jsonLd, $page]);
    }

    /**
     * Defaults for pages that pass no SeoMeta (cart, checkout, pages of other modules, the home page): the layout
     * sections `title` / `meta_description` are used.
     *
     * @param  list<array{name: string, url: string|null}>|null  $breadcrumbs
     */
    public function fallback(string $title, string $description, ?array $breadcrumbs = null): SeoMeta
    {
        if (request()->routeIs('home')) {
            $home = $this->home();

            return $home->description === '' && $description !== '' ? new SeoMeta($home->title, $description, $home->canonical, null, $home->ogType, null, null, $home->ogImage, $home->ogUrl, $home->jsonLd) : $home;
        }

        $url = url()->current();

        return new SeoMeta(
            title: $title !== '' ? $title.' — '.$this->shop() : $this->shop(),
            description: $description,
            canonical: $url,
            ogImage: $this->defaultImage(),
            ogUrl: $url,
            jsonLd: $breadcrumbs !== null ? $this->breadcrumbList($breadcrumbs, $url) : [],
        );
    }

    /**
     * @param  list<array{name: string, url: string|null}>  $breadcrumbs
     */
    private function simple(string $title, string $description, string $canonical, array $breadcrumbs): SeoMeta
    {
        return new SeoMeta(
            title: $title.' — '.$this->shop(),
            description: $description,
            canonical: $canonical,
            ogImage: $this->defaultImage(),
            ogUrl: $canonical,
            jsonLd: $this->breadcrumbList($breadcrumbs, $canonical),
        );
    }

    /**
     * The price of the card for the viewer's group in kopecks (GP-09): the unit price of the page, the cheapest variant for a card with variants; the retail price when none is known.
     */
    private function viewerPrice(Product $product, ProductView $view, ?VariantPickerData $variants): int
    {
        if ($variants !== null && $variants->offers !== []) {
            return min(array_map(fn (array $offer): int => Money::fromRubles($offer['price']), $variants->offers));
        }

        return $view->unitKopecks ?? Money::fromRubles($product->final_price);
    }

    /**
     * RV-20: `aggregateRating` and up to five reviews with a text of the first page, on the product page only, from
     * published reviews only, the numbers those of the page. No query of its own: the reviews block's cache is used.
     *
     * @return array<string, mixed>
     */
    private function ratingJsonLd(Product $product): array
    {
        $settings = app(ReviewSettings::class);
        $count = (int) $product->reviews_count;

        if (! $settings->enabled || ! $settings->json_ld_enabled || $count < max(1, $settings->json_ld_min_reviews) || app(ViewerContext::class)->isPrivate()) {
            return [];
        }

        $reviews = [];

        foreach (app(ReviewListing::class)->summary($product)['items'] as $item) {
            if ($item['body'] === null || count($reviews) >= 5) {
                continue;
            }

            $reviews[] = [
                '@type' => 'Review',
                'author' => ['@type' => 'Person', 'name' => $item['author']],
                'datePublished' => $item['iso'],
                'reviewRating' => ['@type' => 'Rating', 'ratingValue' => $item['rating'], 'bestRating' => 5, 'worstRating' => 1],
                'reviewBody' => Str::limit($item['body'], 500, '…'),
            ];
        }

        return array_filter([
            'aggregateRating' => [
                '@type' => 'AggregateRating',
                'ratingValue' => ReviewRating::decimal((int) $product->rating_sum, $count),
                'reviewCount' => $count,
                'bestRating' => 5,
                'worstRating' => 1,
            ],
            'review' => $reviews,
        ]);
    }

    /**
     * @param  list<string>  $images
     * @return array<string, mixed>
     */
    private function productJsonLd(Product $product, ProductView $view, string $url, string $description, array $images, ?VariantPickerData $variants = null): array
    {
        if ($variants !== null) {
            return $this->variantProductJsonLd($product, $view, $url, $description, $images, $variants);
        }

        $offer = ['@type' => 'Offer', 'url' => $url];

        // CG-06: no price in the structured data for a group that sees no prices; CP-05: nor a contract one.
        if (! $product->price_on_request && ! $view->priceHidden && ! $view->contract) {
            $offer['price'] = Money::toRubles($view->unitKopecks ?? Money::fromRubles($product->final_price));
            $offer['priceCurrency'] = 'RUB';
        }

        $offer['availability'] = 'https://schema.org/'.match (true) {
            $view->productActions->outOfStock => 'OutOfStock',
            $view->productActions->backorder => 'PreOrder',
            default => 'InStock',
        };
        $offer += $this->offerTerms();

        return array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $product->name,
            'description' => $description !== '' ? $description : null,
            'sku' => $product->sku !== '' ? $product->sku : null,
            'brand' => $product->brand ? ['@type' => 'Brand', 'name' => $product->brand] : null,
            'image' => $images !== [] ? $images : null,
            'url' => $url,
            'offers' => $offer,
        ], fn ($value) => $value !== null);
    }

    /**
     * VR-28: a card with variants offers an AggregateOffer (lowest and highest price, number of offers, availability)
     * and the article of the first available variant; opened with `?variant=` it offers that variant as one Offer.
     * The canonical URL stays the card without the parameter.
     *
     * @param  list<string>  $images
     * @return array<string, mixed>
     */
    private function variantProductJsonLd(Product $product, ProductView $view, string $url, string $description, array $images, VariantPickerData $variants): array
    {
        $hidePrice = $product->price_on_request || $view->priceHidden || $view->contract
            || array_filter($variants->variants, fn (array $record): bool => ! empty($record['cp'])) !== [];
        $schema = fn (array $offer): string => 'https://schema.org/'.match (true) {
            ! $offer['available'] => 'OutOfStock',
            $offer['backorder'] => 'PreOrder',
            default => 'InStock',
        };
        $available = array_values(array_filter($variants->offers, fn (array $offer): bool => $offer['available']));

        if ($variants->requested) {
            $index = array_search($variants->selected->id, array_column($variants->variants, 'id'), true);
            $own = $variants->offers[$index === false ? 0 : $index];
            $offer = ['@type' => 'Offer', 'url' => $url, 'sku' => $own['sku']];

            if (! $hidePrice) {
                $offer['price'] = Money::toRubles(Money::fromRubles($own['price']));
                $offer['priceCurrency'] = 'RUB';
            }

            $offer['availability'] = $schema($own);

            if (($gtin = Gtin::valid($own['barcode'])) !== null) {
                $offer['gtin'] = $gtin;
            }

            $sku = $own['sku'];
        } else {
            // Kopecks, never floats (D-006).
            $prices = array_map(fn (array $offer): int => Money::fromRubles($offer['price']), $variants->offers);
            $offer = ['@type' => 'AggregateOffer', 'url' => $url];

            if (! $hidePrice) {
                $offer['lowPrice'] = Money::toRubles(min($prices));
                $offer['highPrice'] = Money::toRubles(max($prices));
                $offer['priceCurrency'] = 'RUB';
            }

            $offer['offerCount'] = count($variants->offers);
            $offer['availability'] = $available === [] ? 'https://schema.org/OutOfStock' : $schema($available[0]);
            $sku = ($available[0] ?? $variants->offers[0])['sku'];
            $offer['offers'] = $this->variantOffers($variants, $url, $hidePrice, $schema);
        }

        $offer += $this->offerTerms();

        return array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $product->name,
            'description' => $description !== '' ? $description : null,
            'sku' => $sku !== '' ? $sku : null,
            'brand' => $product->brand ? ['@type' => 'Brand', 'name' => $product->brand] : null,
            'image' => $images !== [] ? $images : null,
            'url' => $url,
            'offers' => $offer,
        ], fn ($value) => $value !== null);
    }

    /**
     * FD-24: new goods, sold by the shop.
     *
     * @return array<string, mixed>
     */
    private function offerTerms(): array
    {
        return [
            'itemCondition' => 'https://schema.org/NewCondition',
            'seller' => ['@type' => 'Organization', 'name' => $this->shop()],
        ];
    }

    /**
     * FD-24: one Offer per active variant, at most {@see MAX_VARIANT_OFFERS}; no query, everything is in the picker data.
     *
     * @param  Closure(array<string, mixed>): string  $schema
     * @return list<array<string, mixed>>
     */
    private function variantOffers(VariantPickerData $variants, string $url, bool $hidePrice, Closure $schema): array
    {
        $offers = [];

        foreach (array_slice($variants->offers, 0, self::MAX_VARIANT_OFFERS) as $variant) {
            $offer = ['@type' => 'Offer', 'name' => $variant['name'], 'sku' => $variant['sku']];

            if (($gtin = Gtin::valid($variant['barcode'])) !== null) {
                $offer['gtin'] = $gtin;
            }

            // CG-06: a group that sees no prices gets none.
            if (! $hidePrice) {
                $offer['price'] = Money::toRubles(Money::fromRubles($variant['price']));
                $offer['priceCurrency'] = 'RUB';
            }

            $offer['availability'] = $schema($variant);
            $offer['url'] = $url.'?variant='.$variant['id'];
            $offers[] = $offer;
        }

        return $offers;
    }

    /**
     * PB-14: one FAQPage object of the questions shown on the page. Nothing is added when there are none, the
     * markup is switched off, the page is not indexed or it is shown inside Telegram.
     *
     * @param  list<array{question: string, answer: string}>  $items  plain text
     */
    public function withFaq(SeoMeta $meta, array $items): SeoMeta
    {
        if ($items === [] || str_contains((string) $meta->robots, 'noindex') || TelegramMode::active() || ! app(ContentSettings::class)->faq_json_ld) {
            return $meta;
        }

        $questions = array_map(fn (array $item): array => [
            '@type' => 'Question',
            'name' => $item['question'],
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['answer']],
        ], $items);

        return $meta->withJsonLd([
            ...$meta->jsonLd,
            ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $questions],
        ]);
    }

    /**
     * BL-16, BL-17: an article. A draft preview and an article marked «Не индексировать» get no markup.
     *
     * @param  string|null  $rubric  name of the active rubric
     * @param  string|null  $author  name shown on the page; null = the shop is the author
     * @param  list<array{name: string, url: string|null}>  $breadcrumbs
     * @param  array{title: string, url: string}|null  $rss
     */
    public function blogPost(BlogPost $post, ?string $rubric, ?string $author, array $breadcrumbs, bool $indexable, ?array $rss): SeoMeta
    {
        $url = route('blog.show', $post->slug);
        $title = $this->text($post->meta_title) ?: $post->title.' — '.$this->shop();
        $description = $this->text($post->meta_description)
            ?: $this->text($post->excerpt)
            ?: Str::limit($this->excerpt($post->content), 160);
        $cover = $post->coverUrl(BlogPost::COVER_LARGE);
        $image = $cover !== null ? $this->absolute($cover) : null;

        $published = $post->published_at;
        $modified = $published !== null && $post->updated_at !== null && $post->updated_at->lessThan($published) ? $published : $post->updated_at;

        $properties = array_filter([
            'article:published_time' => $published?->toIso8601String(),
            'article:modified_time' => $modified?->toIso8601String(),
            'article:section' => $rubric,
        ]);

        $publisher = array_filter([
            '@type' => 'Organization',
            'name' => $this->shop(),
            'logo' => $this->general->logo ? $this->absolute(Storage::disk('public')->url($this->general->logo)) : null,
        ]);

        $jsonLd = ! $indexable ? [] : [
            array_filter([
                '@context' => 'https://schema.org',
                '@type' => 'BlogPosting',
                'headline' => mb_substr($post->title, 0, 110),
                'description' => $description !== '' ? $description : null,
                'image' => $image !== null ? [$image] : null,
                'datePublished' => $published?->toIso8601String(),
                'dateModified' => $modified?->toIso8601String(),
                'author' => $author !== null ? ['@type' => 'Person', 'name' => $author] : ['@type' => 'Organization', 'name' => $this->shop()],
                'publisher' => $publisher,
                'mainEntityOfPage' => $url,
                'articleSection' => $rubric,
            ], fn ($value) => $value !== null),
            ...$this->breadcrumbList($breadcrumbs, $url),
        ];

        return new SeoMeta(
            title: $title,
            description: Str::limit($description, self::DESCRIPTION_LIMIT, '…'),
            canonical: $url,
            ogType: 'article',
            ogImage: $image ?? $this->defaultImage(),
            ogUrl: $url,
            jsonLd: $jsonLd,
            properties: $properties,
            rss: $rss,
        );
    }

    /**
     * BL-16: the list of the blog or of a rubric. The canonical address keeps `?page` from the second page on.
     *
     * @param  string  $url  address of the first page
     * @param  list<array{name: string, url: string|null}>  $breadcrumbs
     * @param  array{title: string, url: string}|null  $rss
     */
    public function blogList(string $title, ?string $description, int $page, string $url, array $breadcrumbs, ?array $rss): SeoMeta
    {
        $canonical = $page > 1 ? $url.'?page='.$page : $url;

        return new SeoMeta(
            title: $page > 1 ? $title.__('blog.storefront.page_suffix', ['page' => $page]) : $title,
            description: Str::limit($this->text($description), self::DESCRIPTION_LIMIT, '…'),
            canonical: $canonical,
            ogImage: $this->defaultImage(),
            ogUrl: $canonical,
            jsonLd: $this->breadcrumbList($breadcrumbs, $canonical),
            rss: $rss,
        );
    }

    /**
     * @param  list<array{name: string, url: string|null}>  $breadcrumbs
     * @return list<array<string, mixed>>
     */
    private function breadcrumbList(array $breadcrumbs, string $currentUrl): array
    {
        if ($breadcrumbs === []) {
            return [];
        }

        $items = [];

        foreach ($breadcrumbs as $i => $crumb) {
            $items[] = [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'name' => $crumb['name'],
                'item' => $crumb['url'] ?? $currentUrl,
            ];
        }

        return [['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items]];
    }

    /**
     * @param  array<string, string>  $values
     */
    private function fill(string $template, array $values): string
    {
        $values['shop'] = $this->shop();

        $text = preg_replace_callback('/\{(\w+)\}/', fn (array $m): string => $values[$m[1]] ?? '', $template) ?? '';
        $text = preg_replace('/[ \t\r\n]+/', ' ', $text) ?? '';

        return trim($text, " \t\n\r—–-,:;|");
    }

    private function shop(): string
    {
        return $this->general->shop_name;
    }

    private function text(?string $value): string
    {
        return trim((string) $value);
    }

    private function excerpt(?string $html): string
    {
        $text = html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private function defaultImage(): ?string
    {
        $path = $this->seo->og_image ?: $this->general->logo;

        return $path ? $this->absolute(Storage::disk('public')->url($path)) : null;
    }

    private function absolute(string $url): string
    {
        return preg_match('#^https?://#i', $url) === 1 ? $url : url($url);
    }
}
