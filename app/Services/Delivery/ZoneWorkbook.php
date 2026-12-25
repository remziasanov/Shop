<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\AuditAction;
use App\Enums\ZonePlaceType;
use App\Exceptions\DeliveryZoneException;
use App\Models\DeliveryZone;
use App\Models\User;
use App\Services\Export\XlsxBook;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Spatie\SimpleExcel\SimpleExcelReader;
use Throwable;

/**
 * DZ-09: zones and tariffs as an Excel file (sheets «Зоны» and «Тарифы»). Loading checks the whole file and writes it in
 * one transaction: zones are matched by name and their places and tariffs replaced, zones absent from the file stay.
 */
final class ZoneWorkbook
{
    public const MAX_ROWS = 2000;

    public function __construct(
        private readonly ZoneSaver $saver,
        private readonly PermissionService $permissions,
        private readonly DeliveryFeatures $features,
        private readonly AuditLogger $audit,
    ) {}

    public function export(string $path, User $actor): void
    {
        $this->authorize($actor, 'view');

        $methods = $this->saver->zoneMethods();
        $zones = DeliveryZone::query()->with(['places', 'rates'])->orderBy('sort_order')->orderBy('id')->get();
        $book = new XlsxBook($path);

        try {
            $book->sheet(__('delivery_zones.excel.zones'), [1 => 30, 5 => 26, 6 => 30]);
            $book->header(self::headers('zones'));

            foreach ($zones as $zone) {
                $head = [$zone->name, $zone->is_active ? __('export.yes') : __('export.no'), $zone->is_default ? __('export.yes') : __('export.no'), $zone->sort_order];

                if ($zone->places->isEmpty()) {
                    $book->row($head);
                }

                foreach ($zone->places as $place) {
                    $book->row([...$head, $place->type->label(), Regions::name($place->region_code) ?? '', $place->value]);
                }
            }

            $book->sheet(__('delivery_zones.excel.rates'), [1 => 30, 2 => 26]);
            $book->header(self::headers('rates'));

            foreach ($zones as $zone) {
                foreach ($zone->rates as $rate) {
                    $book->row([
                        $zone->name,
                        $methods[$rate->method_code] ?? $rate->method_code,
                        Measure::kgFromGrams($rate->weight_to_g),
                        $book->money(Money::fromRubles($rate->price)),
                        $rate->days_min,
                        $rate->days_max,
                        $rate->extra_per_kg === null ? null : $book->money(Money::fromRubles($rate->extra_per_kg)),
                    ]);
                }
            }
        } finally {
            $book->close();
        }
    }

    /**
     * @return int number of zones written
     *
     * @throws DeliveryZoneException nothing was written
     * @throws AuthorizationException
     */
    public function import(string $path, User $actor): int
    {
        $this->authorize($actor, 'update');
        $zones = $this->read($path);

        return DB::transaction(function () use ($zones, $actor): int {
            $existing = DeliveryZone::query()->lockForUpdate()->get()->keyBy(fn (DeliveryZone $zone): string => mb_strtolower($zone->name));
            // Places move between the zones of the file: free them all first.
            $ids = [];

            foreach ($zones as $key => $data) {
                if ($existing->has($key)) {
                    $ids[] = $existing[$key]->id;
                }
            }

            DB::table('delivery_zone_places')->whereIn('zone_id', $ids)->delete();
            DB::table('delivery_zones')->whereIn('id', $ids)->update(['is_default' => false]);

            $places = 0;
            $rates = 0;

            foreach ($zones as $key => $data) {
                try {
                    $this->saver->save($existing->get($key), $data, $actor, record: false);
                } catch (DeliveryZoneException $e) {
                    throw new DeliveryZoneException(__('delivery_zones.excel.zone_error', ['zone' => $data['name'], 'error' => $e->getMessage()]));
                }

                $places += count($data['places']);
                $rates += count($data['rates']);
            }

            $this->audit->record(AuditAction::DeliveryZonesImported, $actor, null, ['zones' => count($zones), 'places' => $places, 'rates' => $rates]);

            return count($zones);
        });
    }

    /**
     * @return array<string, array{name: string, is_active: bool, is_default: bool, sort_order: int, places: list<array<string, string>>, rates: list<array<string, mixed>>}>
     */
    private function read(string $path): array
    {
        $zones = [];
        $rows = 0;

        foreach (['zones', 'rates'] as $sheet) {
            foreach ($this->sheet($path, __('delivery_zones.excel.'.$sheet)) as $number => $cells) {
                if (++$rows > self::MAX_ROWS) {
                    throw new DeliveryZoneException(__('delivery_zones.excel.too_long', ['max' => self::MAX_ROWS]));
                }

                $name = $cells[0];
                $key = mb_strtolower($name);
                $where = ['sheet' => __('delivery_zones.excel.'.$sheet), 'row' => $number];

                if ($name === '') {
                    throw new DeliveryZoneException(__('delivery_zones.excel.no_name', $where));
                }

                if ($sheet === 'zones') {
                    $zones[$key] ??= ['name' => $name, 'is_active' => $this->yes($cells[1], true), 'is_default' => $this->yes($cells[2], false), 'sort_order' => (int) $cells[3], 'places' => [], 'rates' => []];

                    if ($cells[4] === '') {
                        continue;
                    }

                    $type = $this->placeType($cells[4]) ?? throw new DeliveryZoneException(__('delivery_zones.excel.bad_type', $where));
                    $region = $type === ZonePlaceType::PostalPrefix ? '' : ($this->regionCode($cells[5]) ?? throw new DeliveryZoneException(__('delivery_zones.excel.bad_region', $where)));
                    $zones[$key]['places'][] = ['type' => $type->value, 'region_code' => $region, 'value' => $cells[6]];

                    continue;
                }

                if (! isset($zones[$key])) {
                    throw new DeliveryZoneException(__('delivery_zones.excel.unknown_zone', $where));
                }

                $zones[$key]['rates'][] = [
                    'method_code' => $this->methodCode($cells[1]) ?? throw new DeliveryZoneException(__('delivery_zones.excel.bad_method', $where)),
                    'weight_to' => $cells[2],
                    'price' => $cells[3],
                    'days_min' => $cells[4],
                    'days_max' => $cells[5],
                    'extra_per_kg' => $cells[6],
                ];
            }
        }

        if ($zones === []) {
            throw new DeliveryZoneException(__('delivery_zones.excel.empty'));
        }

        return $zones;
    }

    /**
     * The data rows of a sheet as seven trimmed strings, keyed by the Excel row number.
     *
     * @return array<int, list<string>>
     */
    private function sheet(string $path, string $name): array
    {
        try {
            $reader = SimpleExcelReader::create($path, 'xlsx');

            try {
                if (! $reader->hasSheet($name)) {
                    throw new DeliveryZoneException(__('delivery_zones.excel.no_sheet', ['sheet' => $name]));
                }

                $rows = [];
                $number = 1;

                foreach ($reader->fromSheetName($name)->noHeaderRow()->getRows() as $row) {
                    if ($number > 1) {
                        $cells = array_map(fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '', array_slice(array_pad(array_values($row), 7, ''), 0, 7));

                        if (implode('', $cells) !== '') {
                            $rows[$number] = $cells;
                        }
                    }

                    if (++$number > self::MAX_ROWS + 2) {
                        break;
                    }
                }

                return $rows;
            } finally {
                $reader->close();
            }
        } catch (DeliveryZoneException $e) {
            throw $e;
        } catch (Throwable) {
            throw new DeliveryZoneException(__('delivery_zones.excel.unreadable'));
        }
    }

    /** @return list<string> */
    private static function headers(string $sheet): array
    {
        return array_values((array) __('delivery_zones.excel.headers.'.$sheet));
    }

    private function yes(string $value, bool $default): bool
    {
        return $value === '' ? $default : in_array(mb_strtolower($value), ['да', '1', 'yes', 'true'], true);
    }

    private function placeType(string $value): ?ZonePlaceType
    {
        foreach (ZonePlaceType::cases() as $type) {
            if (mb_strtolower($value) === mb_strtolower($type->label()) || $value === $type->value) {
                return $type;
            }
        }

        return null;
    }

    private function regionCode(string $value): ?string
    {
        foreach (Regions::codes() as $code) {
            if ($value === $code || mb_strtolower($value) === mb_strtolower((string) Regions::name($code))) {
                return $code;
            }
        }

        return null;
    }

    private function methodCode(string $value): ?string
    {
        foreach ($this->saver->zoneMethods() as $code => $name) {
            if ($value === (string) $code || mb_strtolower($value) === mb_strtolower($name)) {
                return (string) $code;
            }
        }

        return null;
    }

    private function authorize(User $actor, string $action): void
    {
        if (! $this->features->zones() || ! $this->permissions->allows($actor, 'delivery_zones.'.$action)) {
            throw new AuthorizationException;
        }
    }
}
