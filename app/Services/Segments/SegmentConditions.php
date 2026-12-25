<?php

declare(strict_types=1);

namespace App\Services\Segments;

use App\Enums\MarketingChannel;
use App\Enums\OrderChannel;
use App\Enums\SegmentConditionType;
use App\Exceptions\SegmentException;
use DateTimeImmutable;

/**
 * The validated list of conditions of a segment (SG-02, SG-03). Unknown types, extra fields and values outside the
 * lists are refused; money is kopecks. Stored shapes:
 *
 *  - group: group_ids · registered: mode within|before (days) or between (from, to as Y-m-d)
 *  - orders_count, orders_total: from and / or to (orders_total in kopecks)
 *  - last_order: mode within|before, days · bought_category: category_ids, days? · bought_product: product_ids, days?
 *  - channel: channels · has_telegram: value (bool) · consent: value email|telegram|any|none
 */
final readonly class SegmentConditions
{
    public const MAX = 10;

    public const MAX_PRODUCTS = 20;

    public const MAX_VALUES = 100;

    public const MAX_DAYS = 3650;

    public const MAX_COUNT = 1_000_000;

    /** 10 billion rubles in kopecks. */
    public const MAX_TOTAL = 1_000_000_000_000;

    public const CHANNELS = [OrderChannel::Web, OrderChannel::Pwa, OrderChannel::Telegram];

    public const CONSENT_VALUES = ['email', 'telegram', 'any', 'none'];

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function __construct(public array $items) {}

    /**
     * @throws SegmentException
     */
    public static function fromArray(mixed $raw): self
    {
        if (! is_array($raw) || $raw === [] || ! array_is_list($raw)) {
            throw new SegmentException(__('segments.errors.no_conditions'));
        }

        if (count($raw) > self::MAX) {
            throw new SegmentException(__('segments.errors.too_many_conditions', ['max' => self::MAX]));
        }

        return new self(array_map(self::item(...), $raw));
    }

    public function usesStats(): bool
    {
        foreach ($this->items as $item) {
            if (SegmentConditionType::from($item['type'])->usesStats()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ids the conditions of one type refer to.
     *
     * @return list<int>
     */
    public function ids(SegmentConditionType $type): array
    {
        $key = match ($type) {
            SegmentConditionType::Group => 'group_ids',
            SegmentConditionType::BoughtCategory => 'category_ids',
            SegmentConditionType::BoughtProduct => 'product_ids',
            default => null,
        };
        $ids = [];

        foreach ($this->items as $item) {
            if ($key !== null && $item['type'] === $type->value) {
                $ids = [...$ids, ...$item[$key]];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return array<string, mixed>
     */
    private static function item(mixed $item): array
    {
        $type = is_array($item) && is_string($item['type'] ?? null) ? SegmentConditionType::tryFrom($item['type']) : null;

        if ($type === null) {
            throw new SegmentException(__('segments.errors.unknown_condition'));
        }

        $allowed = match ($type) {
            SegmentConditionType::Group => ['group_ids'],
            SegmentConditionType::Registered => ['mode', 'days', 'from', 'to'],
            SegmentConditionType::OrdersCount, SegmentConditionType::OrdersTotal => ['from', 'to'],
            SegmentConditionType::LastOrder => ['mode', 'days'],
            SegmentConditionType::BoughtCategory => ['category_ids', 'days'],
            SegmentConditionType::BoughtProduct => ['product_ids', 'days'],
            SegmentConditionType::Channel => ['channels'],
            SegmentConditionType::HasTelegram, SegmentConditionType::Consent => ['value'],
        };

        if (array_diff(array_keys($item), ['type', ...$allowed]) !== []) {
            throw self::invalid($type);
        }

        $clean = ['type' => $type->value];

        return $clean + match ($type) {
            SegmentConditionType::Group => ['group_ids' => self::idList($item['group_ids'] ?? null, $type, self::MAX_VALUES)],
            SegmentConditionType::Registered => self::registered($item),
            SegmentConditionType::OrdersCount => self::range($item, $type, self::MAX_COUNT),
            SegmentConditionType::OrdersTotal => self::range($item, $type, self::MAX_TOTAL),
            SegmentConditionType::LastOrder => [
                'mode' => self::oneOf($item['mode'] ?? null, ['within', 'before'], $type),
                'days' => self::int($item['days'] ?? null, 1, self::MAX_DAYS, $type),
            ],
            SegmentConditionType::BoughtCategory => ['category_ids' => self::idList($item['category_ids'] ?? null, $type, self::MAX_VALUES)] + self::period($item, $type),
            SegmentConditionType::BoughtProduct => ['product_ids' => self::idList($item['product_ids'] ?? null, $type, self::MAX_PRODUCTS)] + self::period($item, $type),
            SegmentConditionType::Channel => ['channels' => self::channels($item['channels'] ?? null, $type)],
            SegmentConditionType::HasTelegram => ['value' => is_bool($item['value'] ?? null) ? $item['value'] : throw self::invalid($type)],
            SegmentConditionType::Consent => ['value' => self::oneOf($item['value'] ?? null, self::CONSENT_VALUES, $type)],
        };
    }

    /**
     * @param  array<mixed>  $item
     * @return array<string, mixed>
     */
    private static function registered(array $item): array
    {
        $type = SegmentConditionType::Registered;
        $mode = self::oneOf($item['mode'] ?? null, ['within', 'before', 'between'], $type);

        if ($mode !== 'between') {
            if (isset($item['from']) || isset($item['to'])) {
                throw self::invalid($type);
            }

            return ['mode' => $mode, 'days' => self::int($item['days'] ?? null, 1, self::MAX_DAYS, $type)];
        }

        $from = self::date($item['from'] ?? null, $type);
        $to = self::date($item['to'] ?? null, $type);

        if (isset($item['days']) || $from > $to) {
            throw self::invalid($type);
        }

        return ['mode' => $mode, 'from' => $from, 'to' => $to];
    }

    /**
     * @param  array<mixed>  $item
     * @return array<string, int>
     */
    private static function range(array $item, SegmentConditionType $type, int $max): array
    {
        $range = [];

        foreach (['from', 'to'] as $key) {
            if (($item[$key] ?? null) !== null) {
                $range[$key] = self::int($item[$key], 0, $max, $type);
            }
        }

        if ($range === [] || (isset($range['from'], $range['to']) && $range['from'] > $range['to'])) {
            throw self::invalid($type);
        }

        return $range;
    }

    /**
     * @param  array<mixed>  $item
     * @return array<string, int>
     */
    private static function period(array $item, SegmentConditionType $type): array
    {
        return ($item['days'] ?? null) === null ? [] : ['days' => self::int($item['days'], 1, self::MAX_DAYS, $type)];
    }

    private static function int(mixed $value, int $min, int $max, SegmentConditionType $type): int
    {
        if (is_string($value) && preg_match('/^\d{1,15}$/', $value) === 1) {
            $value = (int) $value;
        }

        if (! is_int($value) || $value < $min || $value > $max) {
            throw self::invalid($type);
        }

        return $value;
    }

    /**
     * @return list<int>
     */
    private static function idList(mixed $value, SegmentConditionType $type, int $max): array
    {
        if (! is_array($value) || $value === [] || count($value) > $max) {
            throw self::invalid($type);
        }

        $ids = array_values(array_unique(array_map(fn (mixed $id): int => self::int($id, 1, PHP_INT_MAX, $type), array_values($value))));
        sort($ids);

        return $ids;
    }

    /**
     * @return list<string>
     */
    private static function channels(mixed $value, SegmentConditionType $type): array
    {
        $allowed = array_map(fn (OrderChannel $channel): string => $channel->value, self::CHANNELS);

        if (! is_array($value) || $value === []) {
            throw self::invalid($type);
        }

        return array_values(array_unique(array_map(fn (mixed $channel): string => self::oneOf($channel, $allowed, $type), array_values($value))));
    }

    /**
     * @param  list<string>  $allowed
     */
    private static function oneOf(mixed $value, array $allowed, SegmentConditionType $type): string
    {
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            throw self::invalid($type);
        }

        return $value;
    }

    private static function date(mixed $value, SegmentConditionType $type): string
    {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw self::invalid($type);
        }

        return $value;
    }

    private static function invalid(SegmentConditionType $type): SegmentException
    {
        return new SegmentException(__('segments.errors.invalid_condition', ['condition' => $type->label()]));
    }

    /** The column of the consent of one channel. */
    public static function consentColumn(MarketingChannel $channel): string
    {
        return $channel === MarketingChannel::Email ? 'marketing_email_at' : 'marketing_telegram_at';
    }
}
