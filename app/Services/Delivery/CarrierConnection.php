<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Enums\CarrierCheckResult;
use App\Enums\CarrierCode;
use App\Enums\DeliveryFailureKind;
use App\Enums\DeliveryRequestOperation;
use App\Enums\QuoteMode;
use App\Exceptions\CarrierFailure;
use App\Services\Delivery\Carriers\CarrierClient;
use App\Services\Delivery\Carriers\CarrierManager;
use App\Settings\DeliverySettings;
use App\Support\AtomicRateLimiter;
use Throwable;

/**
 * The keys of a service and «Проверить подключение» (DL-04, DL-05). The callers check `settings.delivery.update`; the
 * values are never returned, logged or journalled.
 */
final class CarrierConnection
{
    public const CHECKS_PER_MINUTE = 6;

    public function __construct(
        private readonly CarrierManager $carriers,
        private readonly CarrierClient $client,
        private readonly DeliverySettings $settings,
    ) {}

    /**
     * Stores the typed keys; an empty one keeps the stored value.
     *
     * @param  array<string, mixed>  $typed  by field name
     * @return bool whether anything changed
     */
    public function storeKeys(CarrierCode $code, array $typed): bool
    {
        $keys = $this->carriers->secrets($code);
        $before = $keys;

        foreach ($this->carriers->driver($code)->credentialFields() as $field) {
            $value = trim((string) (is_string($typed[$field->name] ?? null) ? $typed[$field->name] : ''));

            if ($value !== '') {
                $keys[$field->name] = $value;
            }
        }

        if ($keys === $before) {
            return false;
        }

        $this->settings->{$code->setting('secrets')} = $keys;
        $this->settings->save();

        return true;
    }

    /** «Удалить ключи»: the service is switched off with them. */
    public function deleteKeys(CarrierCode $code): void
    {
        $this->settings->{$code->setting('secrets')} = null;
        $this->settings->{$code->setting('check')} = null;
        $this->settings->{$code->setting('enabled')} = false;
        $this->settings->save();
    }

    /**
     * @return CarrierCheckResult|null null = too many checks by this user in a minute, or the keys are not filled
     */
    public function check(CarrierCode $code, int $userId): ?CarrierCheckResult
    {
        if (! $this->carriers->complete($code) || AtomicRateLimiter::hit('delivery:check:'.$userId, 60) > self::CHECKS_PER_MINUTE) {
            return null;
        }

        try {
            $this->client->send($code, $this->carriers->driver($code)->checkCall(), DeliveryRequestOperation::Check, QuoteMode::Staff);
            $result = CarrierCheckResult::Ok;
        } catch (CarrierFailure $e) {
            $result = $e->kind === DeliveryFailureKind::Auth ? CarrierCheckResult::BadKeys : CarrierCheckResult::NoAnswer;
        } catch (Throwable) {
            // A refusal of the harmless request, or an answer nobody can read.
            $result = CarrierCheckResult::NoAnswer;
        }

        $this->settings->{$code->setting('check')} = ['result' => $result->value, 'at' => now()->toIso8601String(), 'fingerprint' => $this->carriers->fingerprint($code)];
        $this->settings->save();

        return $result;
    }
}
