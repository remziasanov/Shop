<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerSegments\Support;

use App\Enums\SegmentConditionType;
use App\Support\Money;
use InvalidArgumentException;

/**
 * The repeater of the segment form and the stored conditions have different shapes: one field per meaning in the form,
 * only the fields of the chosen type in the storage, rubles in the form and kopecks stored. The result is validated by
 * SegmentConditions.
 */
final class SegmentFormData
{
    /**
     * @param  array<mixed>  $items  the repeater state (keys are ignored)
     * @return list<array<string, mixed>>
     */
    public static function toStored(array $items): array
    {
        return array_values(array_map(fn (mixed $item): array => self::stored(is_array($item) ? $item : []), $items));
    }

    /**
     * @param  list<array<string, mixed>>  $conditions
     * @return list<array<string, mixed>>
     */
    public static function toForm(array $conditions): array
    {
        return array_map(function (array $item): array {
            $form = ['type' => $item['type'] ?? null];

            return $form + match (SegmentConditionType::tryFrom((string) ($item['type'] ?? ''))) {
                SegmentConditionType::Group => ['group_ids' => $item['group_ids'] ?? []],
                SegmentConditionType::Registered => ['registered_mode' => $item['mode'] ?? null, 'registered_days' => $item['days'] ?? null,
                    'date_from' => $item['from'] ?? null, 'date_to' => $item['to'] ?? null],
                SegmentConditionType::OrdersCount => ['count_from' => $item['from'] ?? null, 'count_to' => $item['to'] ?? null],
                SegmentConditionType::OrdersTotal => [
                    'total_from' => isset($item['from']) ? Money::toRubles((int) $item['from']) : null,
                    'total_to' => isset($item['to']) ? Money::toRubles((int) $item['to']) : null,
                ],
                SegmentConditionType::LastOrder => ['last_mode' => $item['mode'] ?? null, 'last_days' => $item['days'] ?? null],
                SegmentConditionType::BoughtCategory => ['category_ids' => $item['category_ids'] ?? [], 'period_days' => $item['days'] ?? null],
                SegmentConditionType::BoughtProduct => ['product_ids' => $item['product_ids'] ?? [], 'period_days' => $item['days'] ?? null],
                SegmentConditionType::Channel => ['channels' => $item['channels'] ?? []],
                SegmentConditionType::HasTelegram => ['telegram_value' => ($item['value'] ?? false) ? '1' : '0'],
                SegmentConditionType::Consent => ['consent_value' => $item['value'] ?? null],
                null => [],
            };
        }, $conditions);
    }

    /**
     * @param  array<mixed>  $item
     * @return array<string, mixed>
     */
    private static function stored(array $item): array
    {
        $type = SegmentConditionType::tryFrom((string) ($item['type'] ?? ''));
        $filled = fn (array $values): array => array_filter($values, fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
        $list = fn (mixed $value): array => is_array($value) ? array_values($value) : [];

        $values = match ($type) {
            SegmentConditionType::Group => ['group_ids' => $list($item['group_ids'] ?? null)],
            SegmentConditionType::Registered => ($item['registered_mode'] ?? null) === 'between'
                ? ['mode' => 'between', 'from' => self::date($item['date_from'] ?? null), 'to' => self::date($item['date_to'] ?? null)]
                : ['mode' => $item['registered_mode'] ?? null, 'days' => $item['registered_days'] ?? null],
            SegmentConditionType::OrdersCount => ['from' => $item['count_from'] ?? null, 'to' => $item['count_to'] ?? null],
            SegmentConditionType::OrdersTotal => ['from' => self::kopecks($item['total_from'] ?? null), 'to' => self::kopecks($item['total_to'] ?? null)],
            SegmentConditionType::LastOrder => ['mode' => $item['last_mode'] ?? null, 'days' => $item['last_days'] ?? null],
            SegmentConditionType::BoughtCategory => ['category_ids' => $list($item['category_ids'] ?? null), 'days' => $item['period_days'] ?? null],
            SegmentConditionType::BoughtProduct => ['product_ids' => $list($item['product_ids'] ?? null), 'days' => $item['period_days'] ?? null],
            SegmentConditionType::Channel => ['channels' => $list($item['channels'] ?? null)],
            SegmentConditionType::HasTelegram => ['value' => match ((string) ($item['telegram_value'] ?? '')) {
                '1' => true,
                '0' => false,
                default => null,
            }],
            SegmentConditionType::Consent => ['value' => $item['consent_value'] ?? null],
            null => [],
        };

        return ['type' => $type?->value] + $filled($values);
    }

    private static function date(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? substr($value, 0, 10) : null;
    }

    /** An amount that cannot be read is passed on as it is, so the validation refuses it. */
    private static function kopecks(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Money::fromRubles((string) $value);
        } catch (InvalidArgumentException) {
            return $value;
        }
    }
}
