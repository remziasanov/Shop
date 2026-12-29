<?php

declare(strict_types=1);

namespace App\Services\B2b\PriceLists;

use App\Models\Customer;
use App\Models\Product;
use App\Services\Pricing\ContractPrices;
use App\Services\Pricing\PriceResolver;
use App\Services\Users\PermissionService;
use App\Services\Variants\VariantLabel;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;

/**
 * CP-08: «Проверка цены» for a buyer: the contract price of a product (of each active variant) at quantity 1 as
 * {@see PriceResolver} gives it, the first step of the explanation. Needs `price_lists.view` and `customers.view`.
 */
final class ContractPriceExplanation
{
    private const LIMIT = 30;

    public function __construct(
        private readonly ContractPrices $contracts,
        private readonly PriceResolver $resolver,
        private readonly PermissionService $permissions,
        private readonly VariantLabel $labels,
    ) {}

    public function available(): bool
    {
        return $this->contracts->enabled() && $this->permissions->allowsCurrent('price_lists.view') && $this->permissions->allowsCurrent('customers.view');
    }

    /**
     * @return array<int, string>
     */
    public function customers(string $search): array
    {
        if (! $this->available() || trim($search) === '') {
            return [];
        }

        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($search)).'%';

        return Customer::query()
            ->whereNull('anonymized_at')
            ->where(fn (Builder $query) => $query->whereRaw("name like ? escape '!'", [$like])->orWhereRaw("email like ? escape '!'", [$like]))
            ->orderBy('name')->limit(self::LIMIT)->get(['id', 'name', 'email'])
            ->mapWithKeys(fn (Customer $customer): array => [$customer->id => $customer->name.' · '.$customer->email])
            ->all();
    }

    public function customerLabel(int $id): ?string
    {
        $customer = $this->available() ? Customer::query()->find($id) : null;

        return $customer === null ? null : $customer->name.' · '.$customer->email;
    }

    /**
     * @return list<string>
     */
    public function lines(Product $product, int $customerId): array
    {
        $customer = $this->available() ? Customer::query()->find($customerId) : null;

        if ($customer === null) {
            return [];
        }

        $group = $this->contracts->applyPersonal($customer->effectiveGroup(), $customer);
        $units = $product->has_variants ? $product->variants()->where('is_active', true)->get()->each->setRelation('product', $product) : collect([$product]);
        $book = $this->resolver->preload($units, $group);
        $labels = $product->has_variants ? $this->labels->forMany($units) : [];
        $lines = [];

        foreach ($units as $unit) {
            $resolved = $this->resolver->resolve($unit, $group, 1, $book);

            if (! $resolved->isContract()) {
                continue;
            }

            $line = __('b2b.price_lists.preview.line', ['name' => (string) $resolved->priceListName, 'price' => Money::format($resolved->unitPrice)]);
            $lines[] = $product->has_variants ? __('b2b.price_lists.preview.unit', ['unit' => $labels[$unit->id] ?? $unit->sku, 'line' => $line]) : $line;
        }

        return $lines === [] ? [__('b2b.price_lists.preview.none')] : $lines;
    }
}
