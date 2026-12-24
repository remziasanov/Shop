<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where page blocks live and which block types each place allows (PB-02). The order of the types is the order
 * of the block picker.
 */
enum BlockPlace: string
{
    case Home = 'home';
    case Page = 'page';
    case Article = 'article';
    case CategoryTop = 'category_top';
    case CategoryBottom = 'category_bottom';
    case CollectionTop = 'collection_top';
    case CollectionBottom = 'collection_bottom';

    /** @return list<string> */
    public function types(): array
    {
        return match ($this) {
            self::Home, self::Page => ['banner', 'slider', 'categories', 'products', 'text', 'advantages', 'image', 'posts', 'collections', 'faq', 'html'],
            self::Article => ['banner', 'products', 'text', 'advantages', 'image', 'collections', 'faq', 'html'],
            self::CategoryTop, self::CollectionTop => ['banner', 'slider', 'text', 'advantages', 'image'],
            self::CategoryBottom, self::CollectionBottom => ['products', 'text', 'advantages', 'posts', 'collections', 'faq', 'html'],
        };
    }

    public function allows(string $type): bool
    {
        return in_array($type, $this->types(), true);
    }

    /** The home page has no limit on the number and size of blocks. */
    public function isLimited(): bool
    {
        return $this !== self::Home;
    }
}
