<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Enums\GiftCertificateStatus;
use App\Models\Customer;
use App\Models\GiftCertificate;
use Illuminate\Support\Facades\DB;

/**
 * NF-154: the personal data of certificates. Money, numbers and journal rows always stay.
 */
final class CertificatePersonalData
{
    public const RECIPIENT_KEEP_DAYS = 180;

    public function __construct(
        private readonly CertificateFeatures $features,
        private readonly CertificateLedger $ledger,
    ) {}

    /**
     * Anonymization of a customer: named certificates lose the recipient data and the binding and stay valid for the
     * holder of the code; certificates sent to the customer's address (gifts from the shop to a person without a
     * binding) lose the recipient data too. Inside the anonymizer's transaction.
     */
    public function anonymize(Customer $customer, ?string $email = null): void
    {
        if (! $this->features->used()) {
            return;
        }

        $empty = ['recipient_name' => null, 'recipient_email' => null, 'message' => null, 'sent_email' => null, 'version' => DB::raw('version + 1')];
        $email = mb_strtolower(trim((string) $email));

        if ($email !== '') {
            // Also the address a letter went to, when the recipient was changed since (GC-31). The ids are read first:
            // an update by `lower(…)` would lock every certificate until the anonymization commits.
            $sent = DB::table('gift_certificates')->whereRaw('lower(recipient_email) = ? or lower(sent_email) = ?', [$email, $email])->pluck('id')->all();

            if ($sent !== []) {
                DB::table('gift_certificates')->whereIn('id', $sent)->update($empty);
            }
        }

        $ids = GiftCertificate::query()->where('customer_id', $customer->id)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        if ($ids === []) {
            return;
        }

        DB::afterCommit(fn () => CertificateCabinet::forget($customer->id));
        $this->ledger->eraseComments($ids);
        DB::table('gift_certificates')->whereIn('id', $ids)->update(['customer_id' => null] + $empty);
    }

    /**
     * `shop:cleanup`: a recipient without an account is kept while the certificate lives and 180 days more.
     */
    public function purgeRecipients(float $deadline): int
    {
        if (! $this->features->used()) {
            return 0;
        }

        $purged = 0;

        do {
            $ids = GiftCertificate::query()
                ->whereNull('customer_id')
                ->whereIn('status', [GiftCertificateStatus::Used->value, GiftCertificateStatus::Expired->value, GiftCertificateStatus::Voided->value])
                ->where('updated_at', '<', now()->subDays(self::RECIPIENT_KEEP_DAYS))
                ->where(fn ($query) => $query->whereNotNull('recipient_name')->orWhereNotNull('recipient_email')->orWhereNotNull('message')->orWhereNotNull('sent_email'))
                ->limit(500)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $purged += DB::table('gift_certificates')->whereIn('id', $ids)->update(['recipient_name' => null, 'recipient_email' => null, 'message' => null, 'sent_email' => null]);
        } while (microtime(true) < $deadline);

        return $purged;
    }
}
