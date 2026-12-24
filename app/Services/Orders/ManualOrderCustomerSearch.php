<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Models\Customer;
use App\Support\PhoneNormalizer;
use Illuminate\Database\Eloquent\Builder;

/**
 * «Найти покупателя» of the manual order form (DO-02): by name, phone or e-mail among customers that are neither blocked
 * nor anonymized, at most 20 rows. The permission `customers.view` is checked by the caller.
 */
final class ManualOrderCustomerSearch
{
    public const LIMIT = 20;

    /**
     * @return array<int, string> customer id => «Имя · телефон · email»
     */
    public function options(string $term): array
    {
        $term = trim($term);

        if ($term === '') {
            return [];
        }

        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
        $digits = preg_replace('/\D+/', '', $term) ?? '';
        // A number typed with 8 or +7 is stored as +7XXXXXXXXXX.
        $normalized = PhoneNormalizer::normalize($term);

        return $this->available()
            ->where(function (Builder $query) use ($like, $digits, $normalized): void {
                $query->whereRaw("name like ? escape '!'", [$like])
                    ->orWhereRaw("email like ? escape '!'", [$like]);

                if ($normalized !== null) {
                    $query->orWhere('phone', $normalized);
                } elseif (strlen($digits) >= 4) {
                    $query->orWhere('phone', 'like', '%'.$digits.'%');
                }
            })
            ->orderBy('name')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get()
            ->mapWithKeys(fn (Customer $customer): array => [$customer->id => $this->label($customer)])
            ->all();
    }

    public function find(?int $id): ?Customer
    {
        return $id === null ? null : $this->available()->with(['group', 'addresses', 'company'])->find($id);
    }

    public function label(Customer $customer): string
    {
        return implode(' · ', array_filter([$customer->name, $customer->phone, $customer->email]));
    }

    /**
     * @return Builder<Customer>
     */
    private function available(): Builder
    {
        return Customer::query()->whereNull('anonymized_at')->where('is_blocked', false);
    }
}
