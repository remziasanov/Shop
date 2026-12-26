<?php

declare(strict_types=1);

namespace App\Services\Discounts;

use App\Enums\DiscountRuleType;
use App\Enums\OrderChannel;
use App\Models\CustomerGroup;
use App\Models\DiscountRule;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Orders\OrderItemSearch;
use App\Services\Pricing\PriceResolver;
use App\Services\Promo\PromoLine;
use App\Services\Promo\PromoService;
use App\Services\Promo\PromoViewer;
use App\Support\Money;
use App\Support\QtyLimit;
use Carbon\CarbonInterface;

/**
 * DS-24: «Проверить на корзине». A sample cart priced with the active rules (and the unsaved one of the form), the
 * reasons of the rules that did not fire and both variants of DS-12. Writes nothing and counts no promo code.
 */
final class DiscountRulePreview
{
    public function __construct(
        private readonly PriceResolver $resolver,
        private readonly DiscountRuleRepository $repository,
        private readonly AutoDiscounts $auto,
        private readonly DiscountEngine $engine,
        private readonly PromoCombiner $combiner,
        private readonly PromoService $promos,
    ) {}

    /**
     * @param  list<array{unit: string, qty: int}>  $items  `unit` is an option key of {@see OrderItemSearch}
     * @param  DiscountRuleData|null  $draft  the unsaved rule of the form, replacing the stored one of the same id
     * @param  bool  $showCost  whether the staff member may see purchase prices (RP-05)
     * @return array<string, mixed>|null null while there is nothing to calculate
     */
    public function run(array $items, int $groupId, OrderChannel $channel, CarbonInterface $at, ?string $code, ?DiscountRuleData $draft = null, bool $showCost = false): ?array
    {
        $group = CustomerGroup::query()->find($groupId) ?? CustomerGroup::guest();
        $lines = [];
        $discountLines = [];
        $names = [];
        $costs = [];

        foreach ($items as $i => $item) {
            $parsed = OrderItemSearch::parse($item['unit']);
            $qty = max(1, min(QtyLimit::MAX, $item['qty']));

            if ($parsed === null) {
                continue;
            }

            $product = Product::withTrashed()->find($parsed[0]);
            $variant = $parsed[1] === null ? null : ProductVariant::withTrashed()->where('product_id', $parsed[0])->find($parsed[1]);

            if ($product === null || $product->price_on_request || ($parsed[1] !== null && $variant === null)) {
                continue;
            }

            $variant?->setRelation('product', $product);
            $resolved = $this->resolver->resolve($variant ?? $product, $group, $qty);
            $cost = $variant->cost_price ?? $product->cost_price;
            $costs[$i] = $cost === null ? null : Money::fromRubles((string) $cost);
            $line = PromoLine::make($i, $product, $variant?->id, $qty, $resolved->unitPrice, PromoLine::oldPriceOf($resolved));
            $lines[] = $line;
            $discountLines[] = DiscountLine::fromPromoLine($line, $costs[$i]);
            $names[$i] = $product->name.($variant === null ? '' : ' · '.$variant->sku);
        }

        if ($lines === []) {
            return null;
        }

        $rules = $this->repository->active();

        // BT-01: an unsaved «together» rule is not calculated while the feature does not work.
        if ($draft !== null && ($draft->type !== DiscountRuleType::Together || app(TogetherFeature::class)->enabled())) {
            $rules = [...array_values(array_filter($rules, fn (DiscountRuleData $rule): bool => $rule->id !== $draft->id)), $draft];
        }

        $context = new DiscountContext($group->exists ? (int) $group->id : null, $channel, $at, $this->auto->floor());
        $all = $this->engine->evaluate($discountLines, $rules, $context);
        $viewer = new PromoViewer($context->groupId, null, false, null, null);
        $code = trim((string) $code) === '' ? null : trim((string) $code);
        $outcome = $this->combiner->choose($lines, $discountLines, $rules, $context, $code, $viewer);
        $variants = null;

        if ($code !== null) {
            $combinable = $this->engine->evaluate($discountLines, array_values(array_filter($rules, fn (DiscountRuleData $r): bool => $r->combinesWithPromo)), $context);
            $promo = $this->promos->evaluate(array_map(fn (PromoLine $l): PromoLine => $l->withAutoDiscount($combinable->lineFor($l->key)), $lines), $code, $viewer);
            $variants = [
                'a' => Money::format($all->total()),
                'b' => $promo->isApplied() ? Money::format($combinable->total() + $promo->discount) : null,
                'chosen' => $outcome->promo?->isApplied() === true ? 'b' : 'a',
                'message' => $outcome->promo?->message,
            ];
        }

        $chosen = $outcome->discounts;
        $promoResult = $outcome->promo?->isApplied() === true ? $outcome->promo : null;
        $total = 0;
        $rows = [];

        foreach ($lines as $line) {
            $key = $line->key;
            $discount = $chosen->lineFor($key);
            $promoShare = $promoResult?->discountFor($key) ?? 0;
            $rest = $line->regularTotal() - $discount - $promoShare;
            $total += $rest;
            $rows[] = [
                'name' => $names[$key],
                'price' => Money::format($line->unitPrice),
                'qty' => $line->qty,
                'total' => Money::format($line->regularTotal()),
                'rules' => array_map(fn (array $part): string => $part['name'].': −'.Money::format($part['amount']), $chosen->breakdownFor($key)),
                'promo' => $promoShare > 0 ? '−'.Money::format($promoShare) : null,
                'rest' => Money::format($rest),
                'clipped' => ($chosen->clipped[$key] ?? 0) > 0,
                'below_cost' => $showCost && $costs[$key] !== null && $rest < $costs[$key] * $line->qty,
            ];
        }

        return [
            'rows' => $rows,
            'rules' => array_map(fn (AppliedRule $rule): array => ['name' => $rule->rule->name(), 'amount' => Money::format($rule->amount)], $chosen->rules),
            'skipped' => array_map(fn (SkippedRule $skip): array => ['name' => $skip->rule->name(), 'reason' => $this->reason($skip)], $chosen->skipped),
            'variants' => $variants,
            'total' => Money::format($total),
            'show_cost' => $showCost,
        ];
    }

    private function reason(SkippedRule $skip): string
    {
        $missing = $skip->reason === 'subtotal' ? Money::format($skip->missing) : (string) $skip->missing;

        return __('discounts.preview.reasons.'.$skip->reason, ['missing' => $missing, 'name' => (string) $skip->by]);
    }

    /** The draft rule of a stored record, for the list action. */
    public function ofRecord(DiscountRule $rule): DiscountRuleData
    {
        return $this->repository->fromModel($rule);
    }
}
