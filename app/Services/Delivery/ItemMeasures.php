<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\MeasureSource;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\CategoryTree;
use App\Settings\DeliverySettings;

/**
 * Weight and dimensions of a unit: variant, then card, then the nearest category up the tree with a default, then the
 * shop default (WD-03). Dimensions are inherited as a set of three, separately from the weight. Categories come from the
 * cached tree, so there is no query per unit.
 */
final class ItemMeasures
{
    public function __construct(
        private readonly CategoryTree $tree,
        private readonly DeliverySettings $settings,
    ) {}

    public function for(?Product $product, ?ProductVariant $variant = null): ItemMeasure
    {
        $category = $this->fromCategories($product?->category_id);

        [$weight, $weightSource] = match (true) {
            $variant?->weight_g !== null => [$variant->weight_g, MeasureSource::Variant],
            $product?->weight_g !== null => [$product->weight_g, MeasureSource::Product],
            $category['weight'] !== null => [$category['weight'], MeasureSource::Category],
            default => [$this->settings->default_weight_g, MeasureSource::Settings],
        };

        [$sides, $sidesSource] = match (true) {
            ($own = self::sides($variant)) !== null => [$own, MeasureSource::Variant],
            ($own = self::sides($product)) !== null => [$own, MeasureSource::Product],
            $category['dimensions'] !== null => [$category['dimensions'], MeasureSource::Category],
            default => [[$this->settings->default_length_mm, $this->settings->default_width_mm, $this->settings->default_height_mm], MeasureSource::Settings],
        };

        return new ItemMeasure($weight, $sides[0], $sides[1], $sides[2], $weightSource, $sidesSource, $weightSource === MeasureSource::Category ? $category['weight_category'] : null);
    }

    /**
     * @return array{int, int, int}|null all three or nothing
     */
    private static function sides(Product|ProductVariant|null $unit): ?array
    {
        return $unit?->length_mm !== null && $unit->width_mm !== null && $unit->height_mm !== null
            ? [$unit->length_mm, $unit->width_mm, $unit->height_mm]
            : null;
    }

    /**
     * @return array{weight: int|null, weight_category: string|null, dimensions: array{int, int, int}|null}
     */
    private function fromCategories(?int $categoryId): array
    {
        $result = ['weight' => null, 'weight_category' => null, 'dimensions' => null];

        if ($categoryId === null) {
            return $result;
        }

        foreach ($this->tree->selfAndAncestorIds($categoryId) as $id) {
            $node = $this->tree->node($id);

            if ($result['weight'] === null && $node?->defaultWeightG !== null) {
                $result['weight'] = $node->defaultWeightG;
                $result['weight_category'] = $node->name;
            }

            $result['dimensions'] ??= $node?->defaultDimensions;

            if ($result['weight'] !== null && $result['dimensions'] !== null) {
                break;
            }
        }

        return $result;
    }
}
