<?php

declare(strict_types=1);

namespace App\Http\Requests\Account;

use App\Services\Delivery\DeliveryFeatures;
use App\Services\Delivery\Destination;
use App\Services\Delivery\Regions;
use App\Services\PhoneVerification\PhoneVerificationService;
use Closure;
use Illuminate\Validation\Rule;

/**
 * CA-09: an entry of the address book.
 */
class AddressRequest extends AccountRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'label' => ['required', 'string', 'max:100'],
            'recipient_name' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'string', 'max:30', function (string $attribute, mixed $value, Closure $fail): void {
                if (app(PhoneVerificationService::class)->contactPhone(is_string($value) ? $value : null) === null) {
                    $fail(__('sales.errors.phone_invalid'));
                }
            }],
            'address' => ['required', 'string', 'max:500'],
            'is_default' => ['nullable', 'boolean'],
        ] + (app(DeliveryFeatures::class)->addressPriced() ? [
            'region_code' => ['nullable', 'string', Rule::in(Regions::codes())],
            'city' => ['nullable', 'string', 'max:'.Destination::MAX_CITY],
            'postal_code' => ['nullable', 'string', 'regex:/^\d{6}$/'],
        ] : []);
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        /** @var array<string, string> $attributes */
        $attributes = trans('account.addresses.fields');

        return $attributes + [
            'region_code' => __('delivery.checkout.region'),
            'city' => __('delivery.checkout.city'),
            'postal_code' => __('delivery.checkout.postal'),
        ];
    }

    /**
     * @return array{label: string, recipient_name: string, phone: string, address: string, is_default: bool, region_code?: string|null, city?: string|null, postal_code?: string|null}
     */
    public function addressData(): array
    {
        return [
            'label' => (string) $this->validated('label'),
            'recipient_name' => (string) $this->validated('recipient_name'),
            'phone' => (string) app(PhoneVerificationService::class)->contactPhone((string) $this->validated('phone')),
            'address' => (string) $this->validated('address'),
            'is_default' => $this->boolean('is_default'),
        ] + (app(DeliveryFeatures::class)->addressPriced() ? [
            // Hidden while zones are off, so a saved value is kept then.
            'region_code' => $this->filled('region_code') ? (string) $this->validated('region_code') : null,
            'city' => $this->filled('city') ? trim((string) $this->validated('city')) : null,
            'postal_code' => $this->filled('postal_code') ? (string) $this->validated('postal_code') : null,
        ] : []);
    }
}
