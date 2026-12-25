<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Enums\CarrierService;
use App\Enums\DeliveryKind;
use App\Enums\ZoneMiss;
use App\Services\Access\ViewerContext;
use App\Services\Delivery\CarrierRule;
use App\Services\Delivery\DeliveryFeatures;
use App\Settings\SalesSettings;

/**
 * Active delivery and payment methods from the sales settings (SF-44, SF-45).
 *
 * A method is identified by its immutable `code` (CG-09): generated from the name when the method is created (a settings
 * migration filled it for existing rows), never changed by a rename. Rows without a code (old data, tests) get the same
 * generated value on the fly ({@see MethodCodes}). Orders store the method NAME as a snapshot, not the code.
 *
 * Only the methods the viewer's customer group allows are offered and accepted (CG-09, CG-14).
 */
final class CheckoutMethods
{
    public function __construct(
        private readonly SalesSettings $settings,
        private readonly ViewerContext $viewer,
        private readonly DeliveryFeatures $features,
    ) {}

    /**
     * @return list<DeliveryOption>
     */
    public function deliveries(): array
    {
        $keys = MethodCodes::codesOf($this->settings->delivery_methods);
        $access = $this->viewer->access();
        $options = [];

        foreach (array_values($this->settings->delivery_methods) as $index => $row) {
            if (! ($row['is_active'] ?? false) || ! $access->allowsDelivery($keys[$index]) || ! $this->offers($row)) {
                continue;
            }

            $options[] = $this->deliveryOption($keys[$index], $row);
        }

        return $options;
    }

    /**
     * Every active method, without the limits of a customer group (DO-06: a staff member enters an order for anyone).
     *
     * @return list<DeliveryOption>
     */
    public function allDeliveries(): array
    {
        $keys = MethodCodes::codesOf($this->settings->delivery_methods);
        $options = [];

        foreach (array_values($this->settings->delivery_methods) as $index => $row) {
            if (($row['is_active'] ?? false) && $this->offers($row)) {
                $options[] = $this->deliveryOption($keys[$index], $row);
            }
        }

        return $options;
    }

    public function delivery(?string $key): ?DeliveryOption
    {
        foreach ($this->deliveries() as $option) {
            if ($option->key === $key) {
                return $option;
            }
        }

        return null;
    }

    /**
     * DL-06: the switches allow this row; a carrier row also needs its service, and a pickup row the pickup points.
     *
     * @param  array<string, mixed>  $row
     */
    public function offers(array $row): bool
    {
        $kind = self::kindOf($row);

        if (! $this->features->allows($kind)) {
            return false;
        }

        if ($kind !== DeliveryKind::Carrier) {
            return true;
        }

        $rule = CarrierRule::fromRow($row);

        return $rule !== null && $this->features->carrier($rule->carrier)
            && ($rule->service !== CarrierService::Pickup || $this->features->pickup());
    }

    /**
     * @return list<PaymentOption>
     */
    public function payments(): array
    {
        $keys = MethodCodes::codesOf($this->settings->payment_methods);
        $access = $this->viewer->access();
        $options = [];

        foreach (array_values($this->settings->payment_methods) as $index => $row) {
            if (! ($row['is_active'] ?? false) || ! $access->allowsPayment($keys[$index])) {
                continue;
            }

            $options[] = $this->paymentOption($keys[$index], $row);
        }

        return $options;
    }

    /**
     * @return list<PaymentOption>
     */
    public function allPayments(): array
    {
        $keys = MethodCodes::codesOf($this->settings->payment_methods);
        $options = [];

        foreach (array_values($this->settings->payment_methods) as $index => $row) {
            if ($row['is_active'] ?? false) {
                $options[] = $this->paymentOption($keys[$index], $row);
            }
        }

        return $options;
    }

    public function payment(?string $key): ?PaymentOption
    {
        foreach ($this->payments() as $option) {
            if ($option->key === $key) {
                return $option;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function deliveryOption(string $key, array $row): DeliveryOption
    {
        $kind = self::kindOf($row);
        $rule = $kind === DeliveryKind::Carrier ? CarrierRule::fromRow($row) : null;

        return new DeliveryOption(
            $key,
            (string) ($row['name'] ?? ''),
            isset($row['description']) && $row['description'] !== '' ? (string) $row['description'] : null,
            (int) ($row['price'] ?? 0),
            isset($row['free_from']) ? (int) $row['free_from'] : null,
            // DL-06: a courier and a post office need the address, a pickup point does not.
            $rule === null ? (bool) ($row['requires_address'] ?? false) : $rule->service !== CarrierService::Pickup,
            $kind,
            ZoneMiss::tryFrom((string) ($row['zone_miss'] ?? '')) ?? ZoneMiss::Hide,
            $rule,
        );
    }

    /**
     * DZ-02: a row without a kind (every row made before the feature) is `fixed`.
     *
     * @param  array<string, mixed>  $row
     */
    public static function kindOf(array $row): DeliveryKind
    {
        return DeliveryKind::tryFrom((string) ($row['kind'] ?? '')) ?? DeliveryKind::Fixed;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function paymentOption(string $key, array $row): PaymentOption
    {
        return new PaymentOption(
            $key,
            (string) ($row['name'] ?? ''),
            isset($row['description']) && $row['description'] !== '' ? (string) $row['description'] : null,
        );
    }
}
