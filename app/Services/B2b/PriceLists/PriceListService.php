<?php

declare(strict_types=1);

namespace App\Services\B2b\PriceLists;

use App\Enums\AuditAction;
use App\Enums\PriceChangeSource;
use App\Models\Customer;
use App\Models\CustomerCompany;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Pricing\ContractPrices;
use App\Services\Pricing\PriceChangeContext;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * CP-02, CP-08: price lists of the admin panel: the lists themselves, single rows and the assignment to customers. The
 * rights are checked here (RB-11): `price_lists.manage` for the lists and rows, `price_lists.assign` for the assignment.
 */
final class PriceListService
{
    public const MAX_LISTS = 200;

    private const CHUNK = 500;

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
        private readonly PriceListRows $rows,
        private readonly PriceChangeContext $context,
    ) {}

    /**
     * @param  array<string, mixed>  $data  name, code, is_active, valid_from, valid_until, note
     */
    public function create(User $actor, array $data): PriceList
    {
        $this->authorize($actor, 'price_lists.manage');

        if (PriceList::query()->count() >= self::MAX_LISTS) {
            $this->fail('name', __('b2b.price_lists.errors.limit', ['limit' => self::MAX_LISTS]));
        }

        $values = $this->values($data, null);

        return DB::transaction(function () use ($actor, $values): PriceList {
            $list = new PriceList($values);
            $list->forceFill(['created_by_user_id' => $actor->id])->save();
            $this->audit->record(AuditAction::PriceListCreated, $actor, $list, ['name' => $list->name]);

            return $list;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, PriceList $list, array $data): PriceList
    {
        $this->authorize($actor, 'price_lists.manage');
        $values = $this->values($data + [
            'name' => $list->name, 'code' => $list->code, 'is_active' => $list->is_active,
            'valid_from' => $list->valid_from?->toDateString(), 'valid_until' => $list->valid_until?->toDateString(), 'note' => $list->note,
        ], $list->id);

        return DB::transaction(function () use ($actor, $list, $values): PriceList {
            $locked = PriceList::query()->whereKey($list->id)->lockForUpdate()->firstOrFail();
            $termChanged = $locked->valid_until?->toDateString() !== $values['valid_until'];
            $locked->fill($values);
            // CP-07: a new term is reminded of again; CP-05: any change retires the storefront caches.
            $locked->forceFill(['version' => $locked->version + 1] + ($termChanged ? ['expiry_notified_at' => null] : []))->save();
            $this->audit->record(AuditAction::PriceListUpdated, $actor, $locked, ['name' => $locked->name]);

            return $locked;
        });
    }

    /**
     * CP-08: the rows go with the list, the assignments are cleared and the order lines keep the name (CP-10).
     */
    public function delete(User $actor, PriceList $list): void
    {
        $this->authorize($actor, 'price_lists.manage');

        DB::transaction(function () use ($actor, $list): void {
            $this->audit->record(AuditAction::PriceListDeleted, $actor, $list, ['name' => $list->name, 'customers' => $list->customers()->count(), 'companies' => $list->companies()->count()]);
            $list->delete();
        });
    }

    /**
     * One row from the editor: `min_qty` and the price as typed; a null price removes the row.
     *
     * @return 'ok'|'unchanged'
     */
    public function setRow(User $actor, PriceList $list, int $productId, ?int $variantId, int $minQty, ?string $price): string
    {
        $this->authorize($actor, 'price_lists.manage');
        $product = Product::query()->find($productId) ?? $this->fail('product_id', __('b2b.price_lists.errors.unit'));

        if ($variantId !== null && ! ProductVariant::query()->where('product_id', $product->id)->whereKey($variantId)->exists()) {
            $this->fail('variant_id', __('b2b.price_lists.errors.unit'));
        }

        if ($minQty < 1 || $minQty > PriceListRows::MAX_QTY) {
            $this->fail('min_qty', __('b2b.price_lists.errors.min_qty'));
        }

        $kopecks = null;

        if ($price !== null && trim($price) !== '') {
            $kopecks = self::kopecks($price) ?? $this->fail('price', __('b2b.price_lists.errors.price'));
        }

        $result = 'unchanged';
        $this->context->run(PriceChangeSource::Manual, null, function () use ($list, $product, $variantId, $minQty, $kopecks, $actor, &$result): void {
            $this->rows->within($list->id, function (PriceList $locked) use ($product, $variantId, $minQty, $kopecks, $actor, &$result): bool {
                $result = $this->rows->put($locked, $product->id, $variantId, $minQty, $kopecks);

                if ($result === 'limit') {
                    $this->fail('price', __('b2b.price_lists.errors.rows_limit', ['limit' => PriceListRows::MAX_ROWS]));
                }

                if ($result === 'ok') {
                    $this->audit->record(AuditAction::PriceListRowsChanged, $actor, $locked, ['product_id' => $product->id, 'variant_id' => $variantId, 'min_qty' => $minQty]);
                }

                return $result === 'ok';
            });
        }, $actor->id);

        return $result === 'ok' ? 'ok' : 'unchanged';
    }

    public function removeRow(User $actor, PriceListItem $item): void
    {
        $this->setRow($actor, $item->priceList()->firstOrFail(), $item->product_id, $item->variant_id, $item->min_qty, null);
    }

    /**
     * CP-02, CP-08: assigns the list (null takes it away) to customers; anonymized accounts are left alone.
     *
     * @param  list<int>  $customerIds
     * @return int customers changed
     */
    public function assign(User $actor, array $customerIds, ?int $priceListId): int
    {
        $this->authorize($actor, 'price_lists.assign');
        $list = $priceListId === null ? null : (PriceList::query()->find($priceListId) ?? $this->fail('price_list_id', __('b2b.price_lists.errors.gone')));
        $changed = 0;

        DB::transaction(function () use ($actor, $customerIds, $list, &$changed): void {
            foreach (array_chunk(array_values(array_unique($customerIds)), self::CHUNK) as $chunk) {
                $changed += Customer::query()->whereKey($chunk)->whereNull('anonymized_at')
                    ->where(fn ($query) => $list === null
                        ? $query->whereNotNull('price_list_id')
                        : $query->whereNull('price_list_id')->orWhere('price_list_id', '!=', $list->id))
                    ->toBase()->update(['price_list_id' => $list?->id, 'updated_at' => now()]);
            }

            if ($changed > 0) {
                $this->audit->record(AuditAction::PriceListAssigned, $actor, $list, [
                    'name' => $list?->name, 'customers' => $changed, ...(count($customerIds) === 1 ? ['customer_id' => $customerIds[0]] : []),
                ]);
            }
        });

        return $changed;
    }

    /**
     * CP-02, CO-09: assigns the list (null takes it away) to a company; only while companies and contract prices are on.
     */
    public function assignCompany(User $actor, int $companyId, ?int $priceListId): void
    {
        $this->authorize($actor, 'price_lists.assign');
        abort_unless(app(ContractPrices::class)->enabled() && app(CompanyAccess::class)->enabled(), 404);
        $list = $priceListId === null ? null : (PriceList::query()->find($priceListId) ?? $this->fail('price_list_id', __('b2b.price_lists.errors.gone')));

        DB::transaction(function () use ($actor, $companyId, $list): void {
            $company = CustomerCompany::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();

            if ($company->price_list_id === $list?->id) {
                return;
            }

            $company->forceFill(['price_list_id' => $list?->id])->save();
            app(CompanyAccess::class)->refreshCompany($company->id);
            $this->audit->record(AuditAction::PriceListAssigned, $actor, $list, ['name' => $list?->name, 'company_id' => $company->id]);
        });
    }

    /**
     * CP-06: rows priced above retail or below the purchase price are allowed, but pointed out.
     *
     * @return list<string>
     */
    public function warnings(Product|ProductVariant $unit, int $kopecks): array
    {
        $warnings = [];
        $retail = $unit->retailPriceKopecks();

        if ($retail > 0 && $kopecks > $retail) {
            $warnings[] = __('b2b.price_lists.warnings.above_retail', ['price' => Money::format($kopecks), 'retail' => Money::format($retail)]);
        }

        $cost = $unit instanceof ProductVariant ? ($unit->cost_price ?? $unit->product->cost_price) : $unit->cost_price;

        if ($cost !== null && $kopecks < Money::fromRubles((string) $cost)) {
            $warnings[] = __('b2b.price_lists.warnings.below_cost', ['price' => Money::format($kopecks), 'cost' => Money::format(Money::fromRubles((string) $cost))]);
        }

        return $warnings;
    }

    /** A price as typed (comma allowed), 0,01 … 9 999 999,99; null otherwise. */
    public static function kopecks(string $value): ?int
    {
        $value = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim($value));

        if (preg_match('/\A\d{1,7}(\.\d{1,2})?\z/', $value) !== 1) {
            return null;
        }

        $kopecks = Money::fromRubles($value);

        return $kopecks >= 1 ? $kopecks : null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, code: string, is_active: bool, valid_from: string|null, valid_until: string|null, note: string|null}
     */
    private function values(array $data, ?int $id): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        $code = trim((string) ($data['code'] ?? ''));

        if ($name === '' || mb_strlen($name) > 255) {
            $this->fail('name', __('b2b.price_lists.errors.name'));
        }

        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', $code) !== 1) {
            $this->fail('code', __('b2b.price_lists.errors.code'));
        }

        if (PriceList::query()->whereRaw('lower(code) = ?', [strtolower($code)])->when($id !== null, fn ($query) => $query->whereKeyNot($id))->exists()) {
            $this->fail('code', __('b2b.price_lists.errors.code_taken'));
        }

        $from = $this->date($data['valid_from'] ?? null, 'valid_from');
        $until = $this->date($data['valid_until'] ?? null, 'valid_until');

        if ($from !== null && $until !== null && $from > $until) {
            $this->fail('valid_until', __('b2b.price_lists.errors.dates'));
        }

        $note = trim((string) ($data['note'] ?? ''));

        return ['name' => $name, 'code' => $code, 'is_active' => (bool) ($data['is_active'] ?? true), 'valid_from' => $from, 'valid_until' => $until, 'note' => $note === '' ? null : mb_substr($note, 0, 2000)];
    }

    private function date(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse((string) ($value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value))->toDateString();
        } catch (Throwable) {
            $this->fail($field, __('b2b.price_lists.errors.date'));
        }
    }

    private function authorize(User $actor, string $permission): void
    {
        if (! $this->permissions->allows($actor, $permission)) {
            throw new AuthorizationException;
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
