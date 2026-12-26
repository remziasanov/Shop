<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Models\Customer;
use App\Models\GiftCertificate;
use App\Models\GiftCertificateTransaction;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * GC-35: the certificates bound to a customer, as the cabinet shows them: never a code, never a bearer certificate, and
 * links only to the customer's own orders. Nothing is read while the feature is off or was never used.
 */
final class CertificateCabinet
{
    public const OPERATIONS = 50;

    private const CACHE_SECONDS = 86400;

    public function __construct(private readonly CertificateFeatures $features) {}

    /**
     * GC-35: whether the cabinet shows the section. The answer is cached per customer and forgotten when a certificate is
     * bound or unbound ({@see forget()}), so the cabinet page asks nothing about a customer without one.
     */
    public function has(Customer $customer): bool
    {
        return $this->features->enabled() && $this->features->used()
            && Cache::remember(self::key($customer->id), self::CACHE_SECONDS, fn (): bool => GiftCertificate::query()->where('customer_id', $customer->id)->exists());
    }

    public static function forget(?int ...$customerIds): void
    {
        foreach (array_unique(array_filter($customerIds)) as $id) {
            Cache::forget(self::key($id));
        }
    }

    private static function key(int $customerId): string
    {
        return 'certificates.holder.'.$customerId;
    }

    /**
     * @return Collection<int, GiftCertificate>
     */
    public function list(Customer $customer): Collection
    {
        if (! $this->features->enabled() || ! $this->features->used()) {
            return new Collection;
        }

        return GiftCertificate::query()->listed()->where('customer_id', $customer->id)->orderByDesc('id')->limit(20)->get();
    }

    /**
     * The latest operations of the certificates in one query, with the number and the uuid of the customer's own order.
     *
     * @param  Collection<int, GiftCertificate>  $certificates
     * @return array<int, list<GiftCertificateTransaction>> by certificate id
     */
    public function operations(Customer $customer, Collection $certificates): array
    {
        if ($certificates->isEmpty()) {
            return [];
        }

        $rows = GiftCertificateTransaction::query()
            ->leftJoin('orders', fn ($join) => $join->on('orders.id', '=', 'gift_certificate_transactions.order_id')
                ->where('orders.customer_id', '=', $customer->id)->whereNull('orders.deleted_at'))
            ->whereIn('gift_certificate_transactions.gift_certificate_id', $certificates->modelKeys())
            ->orderByDesc('gift_certificate_transactions.id')
            ->limit(self::OPERATIONS * $certificates->count())
            ->select(['gift_certificate_transactions.*', 'orders.uuid as order_uuid', 'orders.number as order_number'])
            ->get();

        $grouped = [];

        foreach ($rows as $row) {
            if (count($grouped[$row->gift_certificate_id] ?? []) < self::OPERATIONS) {
                $grouped[$row->gift_certificate_id][] = $row;
            }
        }

        return $grouped;
    }
}
