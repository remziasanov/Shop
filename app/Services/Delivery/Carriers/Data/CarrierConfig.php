<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers\Data;

use App\Enums\DeclaredValue;
use App\Enums\ShipmentEnvironment;

/** DL-04: the settings of one service other than its keys. */
final readonly class CarrierConfig
{
    /**
     * @param  list<string>  $tariffs  allowed tariffs of the service; empty = the defaults of the driver
     * @param  list<string>  $regions  region codes the pickup points are loaded for; empty = all
     */
    public function __construct(
        public ShipmentEnvironment $environment = ShipmentEnvironment::Test,
        public string $originRegion = '',
        public string $originCity = '',
        public string $originPostal = '',
        public string $originPointCode = '',
        public string $senderName = '',
        public string $senderPhone = '',
        public array $tariffs = [],
        public int $maxWeightG = 30_000,
        public ?int $maxSideMm = null,
        public DeclaredValue $declaredValue = DeclaredValue::Items,
        public int $requestsPerMinute = 60,
        public bool $loadPoints = true,
        public array $regions = [],
        /** SH-01, TK-01, SH-07, NF-132. */
        public bool $createShipments = true,
        public bool $track = true,
        public bool $cashOnDelivery = false,
        public bool $sendEmail = false,
    ) {}

    /**
     * @param  array<string, mixed>  $row  the stored settings; anything wrong falls back to the default
     */
    public static function fromArray(array $row): self
    {
        $string = fn (string $key, int $max = 200): string => is_string($row[$key] ?? null) || is_int($row[$key] ?? null) ? mb_substr(trim((string) $row[$key]), 0, $max) : '';
        $int = fn (string $key, int $default, int $min, int $max): int => is_numeric($row[$key] ?? null) ? min($max, max($min, (int) $row[$key])) : $default;
        $list = fn (string $key): array => array_values(array_filter(array_map(fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '', (array) ($row[$key] ?? [])), fn (string $v): bool => $v !== ''));

        return new self(
            environment: ShipmentEnvironment::tryFrom($string('environment')) ?? ShipmentEnvironment::Test,
            originRegion: $string('origin_region', 8),
            originCity: $string('origin_city', 100),
            originPostal: $string('origin_postal', 6),
            originPointCode: $string('origin_point_code', 64),
            senderName: $string('sender_name', 150),
            senderPhone: $string('sender_phone', 32),
            tariffs: $list('tariffs'),
            maxWeightG: $int('max_weight_g', 30_000, 1, 1_000_000),
            maxSideMm: is_numeric($row['max_side_mm'] ?? null) && (int) $row['max_side_mm'] > 0 ? (int) $row['max_side_mm'] : null,
            declaredValue: DeclaredValue::tryFrom($string('declared_value')) ?? DeclaredValue::Items,
            requestsPerMinute: $int('requests_per_minute', 60, 1, 600),
            loadPoints: (bool) ($row['load_points'] ?? true),
            regions: $list('regions'),
            createShipments: (bool) ($row['create_shipments'] ?? true),
            track: (bool) ($row['track'] ?? true),
            cashOnDelivery: (bool) ($row['cod'] ?? false),
            sendEmail: (bool) ($row['send_email'] ?? false),
        );
    }
}
