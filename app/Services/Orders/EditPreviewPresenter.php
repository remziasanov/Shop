<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\OrderChangeKind;
use App\Enums\OrderType;
use App\Models\OrderItem;
use App\Support\Money;

/**
 * The preview table of the order editor (OE-10) as plain, already formatted arrays: «Позиция / было / станет» with the
 * stock impact of every row, the other changed fields, the totals with the difference and the warnings.
 */
final class EditPreviewPresenter
{
    private const MONEY_FIELDS = ['delivery_price', 'manual_discount'];

    public function __construct(private readonly EditorBundles $bundles) {}

    /**
     * @return array{
     *     rows: list<array{name: string, was: string, will: string, stock: string|null, kind: string, parts: list<string>}>,
     *     fields: list<array{title: string, was: string, will: string}>,
     *     totals: list<array{title: string, was: string, will: string, bold: bool}>,
     *     delta: string,
     *     warnings: list<string>,
     *     changed: bool
     * }
     */
    public function present(EditPlan $plan, OrderType $type, bool $creating = false): array
    {
        $rows = [];

        foreach ($plan->removed as $item) {
            $effect = $plan->effectFor('r'.$item->id);
            $rows[] = [
                'name' => $item->displayName(),
                'was' => $this->line($item->qty, $item->price === null ? 0 : Money::fromRubles($item->price)),
                'will' => __('order_edit.preview.removed'),
                'stock' => $effect === null ? null : OrderEditor::stockNote($effect, $type, 0),
                'kind' => 'removed',
                'parts' => $item->is_bundle ? $this->parts($plan, 0, $item, $type) : [],
            ];
        }

        foreach ($plan->lines as $index => $line) {
            $changed = $line->isNew() || $line->qty !== $line->oldQty || $line->priceChanged();
            $rows[] = [
                'name' => $line->label,
                'was' => $line->isNew() ? '—' : $this->line($line->oldQty, (int) $line->oldPrice),
                'will' => $this->line($line->qty, $line->price),
                'stock' => $line->effect === null ? null : OrderEditor::stockNote($line->effect, $type, $line->qty),
                'kind' => $line->isNew() ? 'added' : ($changed ? 'changed' : 'same'),
                'parts' => $line->bundle === null ? [] : $this->parts($plan, $index, null, $type),
            ];
        }

        $fields = [];

        foreach ($plan->changes as $change) {
            if ($change->kind === OrderChangeKind::Stock || $change->itemId !== null || $change->label !== null || $change->field === null) {
                continue;
            }

            if (in_array($change->field, ['items_total', 'total', 'promo_discount', 'auto_discount', 'points_discount'], true)) {
                continue;
            }

            $fields[] = [
                'title' => __('order_edit.fields.'.$change->field),
                'was' => $this->fieldValue($change->field, $change->old),
                'will' => $this->fieldValue($change->field, $change->new),
            ];
        }

        $totals = [
            ['title' => __('order_edit.fields.items_total'), 'was' => Money::format($plan->oldItemsTotal), 'will' => Money::format($plan->newItemsTotal), 'bold' => false],
        ];

        if ($plan->oldAutoDiscount > 0 || $plan->autoDiscount > 0) {
            $totals[] = ['title' => __('order_edit.fields.auto_discount'), 'was' => Money::format($plan->oldAutoDiscount), 'will' => Money::format($plan->autoDiscount), 'bold' => false];
        }

        if ($plan->oldPromoDiscount > 0 || $plan->promoDiscount > 0) {
            $totals[] = ['title' => __('order_edit.fields.promo_discount'), 'was' => Money::format($plan->oldPromoDiscount), 'will' => Money::format($plan->promoDiscount), 'bold' => false];
        }

        if ($plan->oldPoints > 0 || $plan->points > 0) {
            $totals[] = ['title' => __('order_edit.fields.points_discount'), 'was' => Money::format($plan->oldPoints * 100), 'will' => Money::format($plan->points * 100), 'bold' => false];
        }

        // A new order shows every part of the total (DO-06); there is nothing «before».
        if ($creating) {
            foreach (['manual_discount' => $plan->manualDiscount, 'delivery_price' => $plan->deliveryPrice] as $field => $amount) {
                $totals[] = ['title' => __('order_edit.fields.'.$field), 'was' => '—', 'will' => Money::format($amount), 'bold' => false];
            }
        }

        $totals[] = ['title' => __('order_edit.fields.total'), 'was' => Money::format($plan->oldTotal), 'will' => Money::format($plan->newTotal), 'bold' => true];

        $delta = $plan->totalDelta();

        return [
            'rows' => $rows,
            // A new order has no previous values to compare with.
            'fields' => $creating ? [] : $fields,
            'totals' => $totals,
            'delta' => $delta === 0 ? '0' : ($delta > 0 ? '+' : '−').Money::format(abs($delta)),
            'warnings' => $plan->warnings,
            'changed' => $plan->hasChanges(),
        ];
    }

    /**
     * BN-41: under a bundle line, the composition with the effect on the stock of each component.
     *
     * @return list<string>
     */
    private function parts(EditPlan $plan, int $index, ?OrderItem $removed, OrderType $type): array
    {
        return array_map(function (array $part) use ($type): string {
            $note = $part['effect'] === null ? null : OrderEditor::stockNote($part['effect'], $type, $part['qty']);

            return $note === null ? $part['name'] : $part['name'].': '.$note;
        }, $this->bundles->effects($plan, $index, $removed));
    }

    private function line(int $qty, int $price): string
    {
        return $qty.' × '.Money::format($price).' = '.Money::format($qty * $price);
    }

    private function fieldValue(string $field, ?string $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return in_array($field, self::MONEY_FIELDS, true) ? Money::format(Money::fromRubles($value)) : $value;
    }
}
