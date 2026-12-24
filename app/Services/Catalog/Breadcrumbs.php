<?php

declare(strict_types=1);

namespace App\Services\Catalog;

/**
 * Breadcrumb trails for storefront pages (SF-06). Items are ['name' => string, 'url' => string|null];
 * the last item (the current page) has no url.
 */
final class Breadcrumbs
{
    public function __construct(private readonly CategoryTree $tree) {}

    /**
     * Home > Catalog > ancestors > the category (as the current page unless $extra is given).
     *
     * @param  string|null  $extra  name of a page below the category (e.g. a product); the category then becomes a link
     * @return list<array{name: string, url: string|null}>
     */
    public function forCategory(int $categoryId, ?string $extra = null): array
    {
        $items = [
            ['name' => __('storefront.breadcrumbs.home'), 'url' => route('home')],
            ['name' => __('storefront.breadcrumbs.catalog'), 'url' => route('catalog.index')],
        ];

        foreach ($this->tree->breadcrumbs($categoryId) as $node) {
            $items[] = ['name' => $node->name, 'url' => route('catalog.category', $node->slug)];
        }

        if ($extra === null) {
            $items[array_key_last($items)]['url'] = null;
        } else {
            $items[] = ['name' => $extra, 'url' => null];
        }

        return $items;
    }

    /**
     * Home > Catalog (the current page).
     *
     * @return list<array{name: string, url: string|null}>
     */
    public function forCatalog(): array
    {
        return [
            ['name' => __('storefront.breadcrumbs.home'), 'url' => route('home')],
            ['name' => __('storefront.breadcrumbs.catalog'), 'url' => null],
        ];
    }

    /**
     * Home > the page (SF-06, SF-70).
     *
     * @return list<array{name: string, url: string|null}>
     */
    public function forPage(string $title): array
    {
        return [
            ['name' => __('storefront.breadcrumbs.home'), 'url' => route('home')],
            ['name' => $title, 'url' => null],
        ];
    }

    /**
     * Home > the blog (BL-10); with $rubric or $title the section becomes a link.
     *
     * @param  array{name: string, url: string}|null  $rubric  the rubric of an article
     * @param  string|null  $title  the current page below the section (a rubric or an article)
     * @return list<array{name: string, url: string|null}>
     */
    public function forBlog(string $section, ?string $title = null, ?array $rubric = null): array
    {
        $items = [
            ['name' => __('storefront.breadcrumbs.home'), 'url' => route('home')],
            ['name' => $section, 'url' => $title === null ? null : route('blog.index')],
        ];

        if ($rubric !== null) {
            $items[] = $rubric;
        }

        if ($title !== null) {
            $items[] = ['name' => $title, 'url' => null];
        }

        return $items;
    }
}
