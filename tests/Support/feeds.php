<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\Feeds\YmlFeedBuilder;
use App\Settings\MarketingSettings;
use Illuminate\Support\Facades\Storage;

/**
 * The feed switched on, with the photo filter off unless asked (most tests create no photos).
 *
 * @param  array<string, mixed>  $values
 */
function feedSettings(array $values = []): void
{
    setSettings(MarketingSettings::class, array_merge(['feed_enabled' => true, 'feed_with_photo_only' => false], $values));
}

/**
 * Builds the feed now and parses the published file; null when none was published.
 */
function builtFeed(?YmlFeedBuilder $builder = null): ?SimpleXMLElement
{
    ($builder ?? app(YmlFeedBuilder::class))->buildNow();

    return publishedFeed();
}

function publishedFeed(): ?SimpleXMLElement
{
    $disk = Storage::disk('local');

    return $disk->exists(YmlFeedBuilder::PATH) ? new SimpleXMLElement((string) $disk->get(YmlFeedBuilder::PATH)) : null;
}

/**
 * @return array<string, SimpleXMLElement> offers by id
 */
function feedOffers(?SimpleXMLElement $xml): array
{
    $offers = [];

    foreach ($xml?->shop->offers->offer ?? [] as $offer) {
        $offers[(string) $offer['id']] = $offer;
    }

    return $offers;
}

/**
 * @return list<string>
 */
function feedNames(?SimpleXMLElement $xml): array
{
    return array_values(array_map(fn (SimpleXMLElement $offer): string => (string) $offer->name, feedOffers($xml)));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function feedProduct(string $name = 'Лампа', array $attributes = [], ?Category $category = null): Product
{
    return groupProduct($category ?? Category::factory()->create(), $name, $attributes);
}

function feedPhoto(Product $product, int $sort = 0, ?int $valueId = null): ProductImage
{
    return ProductImage::factory()->create(['product_id' => $product->id, 'sort_order' => $sort, 'option_value_id' => $valueId]);
}
