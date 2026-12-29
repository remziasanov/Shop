<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Enums\DiscountRuleType;
use App\Models\Product;
use App\Services\Access\ViewerContext;
use App\Services\Catalog\ProductView;
use App\Services\Orders\OrderChannelResolver;

/**
 * DS-16: at most two lines about the rules that concern a product, under its price. Read from the cached rules; prices
 * in cards, listings, JSON-LD and feeds never change.
 */
final class ProductDiscountHints
{
    public const LIMIT = 2;

    public function __construct(
        private readonly AutoDiscounts $auto,
        private readonly ViewerContext $viewer,
        private readonly OrderChannelResolver $channels,
    ) {}

    /**
     * @return list<array{name: string, text: string}>
     */
    public function for(Product $product, ProductView $view): array
    {
        // Nothing to promise without a price or a cart button.
        if (! $this->auto->enabled() || $view->priceOnRequest || $view->priceHidden || ! $view->productActions->hasCartButton()) {
            return [];
        }

        $groupId = (int) $this->viewer->group()->id;
        $channel = $this->channels->resolve(null);
        $now = now()->getTimestamp();
        $lines = [];

        foreach ($this->auto->rules() as $rule) {
            // BT-04: a «together» rule is shown by its own block.
            if ($rule->type === DiscountRuleType::Together) {
                continue;
            }

            if (! $rule->showHint || ! $rule->isLiveAt($now) || ! $rule->hasChannel($channel) || ! in_array($groupId, $rule->groupIds, true)
                || ! $rule->hasTargets() || ! $rule->inScope((int) $product->id, $product->category_id, $product->brand)
                || (($view->oldPrice !== null || $view->contract) && ! $rule->appliesToDiscounted)) {
                continue;
            }

            $lines[] = ['name' => $rule->name(), 'text' => DiscountTexts::productLine($rule)];

            if (count($lines) === self::LIMIT) {
                break;
            }
        }

        return $lines;
    }
}
