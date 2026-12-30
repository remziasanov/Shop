<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\ConsentSource;
use App\Exceptions\SalesException;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\User;
use App\Services\B2b\Credit\CreditService;
use App\Services\Customers\Companies\CompanyAccess;
use App\Services\Customers\Companies\Membership;
use App\Services\Customers\EmailNormalizer;
use App\Services\Pricing\ContractPrices;
use App\Services\Sales\CheckoutMethods;
use App\Services\Users\PermissionService;
use App\Settings\OrderDeskSettings;
use App\Support\PhoneNormalizer;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Turns the «Создать заказ» form into checked facts (DO-02, DO-03, DO-06, DO-07, DO-08). Nothing of the form is trusted:
 * the customer, the price group, the methods and the lists of the settings are read again here.
 */
final class ManualOrderResolver
{
    public function __construct(
        private readonly PermissionService $permissions,
        private readonly CheckoutMethods $methods,
        private readonly OrderDeskSettings $desk,
    ) {}

    /**
     * @throws SalesException
     * @throws AuthorizationException
     */
    public function resolve(ManualOrderData $data, User $actor): ManualOrderContext
    {
        $name = trim($data->customerName);

        if ($name === '' || mb_strlen($name) > 255) {
            throw new SalesException(__('order_edit.errors.name_invalid'));
        }

        $phone = PhoneNormalizer::normalize($data->customerPhone) ?? throw new SalesException(__('order_edit.errors.phone_invalid'));
        $email = trim((string) $data->customerEmail);
        $email = $email === '' ? null : (EmailNormalizer::normalize($email) ?? throw new SalesException(__('order_edit.errors.email_invalid')));

        $customer = $this->customer($data, $actor);
        $company = $this->company($data, $customer);
        [$priceGroup, $snapshotGroup] = $this->group($data, $customer, $company, $actor);

        // DO-07: the consent is mandatory and cannot be switched off (D-240).
        if (! $data->consent) {
            throw new SalesException(__('order_desk.manual.errors.consent_required'));
        }

        if ($data->consentSource === null || $data->consentSource === ConsentSource::Form) {
            throw new SalesException(__('order_desk.manual.errors.consent_source_required'));
        }

        $delivery = null;
        $deliveries = $this->methods->allDeliveries();

        if ($data->deliveryMethod !== null && $data->deliveryMethod !== '') {
            foreach ($deliveries as $option) {
                if ($option->key === $data->deliveryMethod) {
                    $delivery = $option;
                }
            }

            if ($delivery === null) {
                throw new SalesException(__('sales.errors.delivery_invalid'));
            }
        } elseif ($deliveries !== []) {
            throw new SalesException(__('order_desk.manual.errors.delivery_required'));
        }

        if ($delivery?->requiresAddress === true && trim((string) $data->deliveryAddress) === '') {
            throw new SalesException(__('sales.errors.address_required'));
        }

        if ($data->deliveryPrice !== null && $data->deliveryPrice < 0) {
            throw new SalesException(__('order_edit.errors.amount_invalid'));
        }

        $payment = null;

        if ($data->paymentMethod === CreditService::KEY) {
            // CR-08: deferred payment for a buyer with active terms; the limit is checked when the order is written.
            $credit = app(CreditService::class);
            $account = $customer !== null && $credit->enabled() ? $credit->accountForBuyer($company?->companyId, $customer->id) : null;
            $payment = $account === null ? throw new SalesException(__('b2b.credit.errors.no_account')) : CreditService::option($account);
        } elseif ($data->paymentMethod !== null && $data->paymentMethod !== '') {
            foreach ($this->methods->allPayments() as $option) {
                if ($option->key === $data->paymentMethod) {
                    $payment = $option;
                }
            }

            if ($payment === null) {
                throw new SalesException(__('sales.errors.payment_invalid'));
            }
        }

        $source = trim((string) $data->source);

        if ($source !== '' && ! in_array($source, $this->desk->manual_order_sources, true)) {
            throw new SalesException(__('order_desk.manual.errors.source_invalid'));
        }

        if ($data->desiredDate !== null && $data->desiredDate->copy()->startOfDay()->lt(now()->startOfDay())) {
            throw new SalesException(__('order_desk.manual.errors.desired_date_past'));
        }

        // DO-08: never verified from the admin panel, unless the found customer keeps the number verified before.
        $verified = $customer !== null
            && $customer->phone_verified_at !== null
            && PhoneNormalizer::normalize($customer->phone) === $phone;

        return new ManualOrderContext(
            $customer,
            $priceGroup,
            $snapshotGroup,
            $phone,
            $email,
            $delivery,
            $payment,
            $source === '' ? null : mb_substr($source, 0, 50),
            $data->consentSource,
            $verified,
            $company,
        );
    }

    /**
     * @throws SalesException
     * @throws AuthorizationException
     */
    private function customer(ManualOrderData $data, User $actor): ?Customer
    {
        if ($data->customerId === null) {
            return null;
        }

        if (! $this->permissions->allows($actor, 'customers.view')) {
            throw new AuthorizationException(__('order_desk.manual.errors.customers_forbidden'));
        }

        $customer = Customer::query()->with('group')->find($data->customerId);

        if ($customer === null || $customer->anonymized_at !== null || $customer->is_blocked) {
            throw new SalesException(__('order_desk.manual.errors.customer_unavailable'));
        }

        return $customer;
    }

    /**
     * CO-05: the company the found customer buys for in this order; the membership is checked as at a checkout, under
     * shared locks of the company and the member row, so a removal or block at the same time waits or is seen.
     *
     * @throws SalesException
     */
    private function company(ManualOrderData $data, ?Customer $customer): ?Membership
    {
        if ($data->companyId === null) {
            return null;
        }

        $access = app(CompanyAccess::class);
        $access->flush();
        $membership = $customer !== null && $access->participates($customer) ? $access->lockOrderable($customer, $data->companyId) : null;

        return $membership ?? throw new SalesException(__('b2b.companies.errors.unavailable'));
    }

    /**
     * @return array{0: CustomerGroup, 1: CustomerGroup|null} the group of the prices and the group of the snapshot
     *
     * @throws SalesException
     * @throws AuthorizationException
     */
    private function group(ManualOrderData $data, ?Customer $customer, ?Membership $company, User $actor): array
    {
        if ($customer !== null && $company !== null) {
            // CO-06, CP-03: the group and the price list of the company.
            $group = app(ContractPrices::class)->applyForOrder(app(CompanyAccess::class)->group($customer, $company), $customer->id, $company->companyId);

            return [$group, $group];
        }

        if ($customer !== null) {
            // CP-05: a manual order is priced with the buyer's price list.
            $group = app(ContractPrices::class)->applyPersonal($customer->effectiveGroup(), $customer);

            return [$group, $group];
        }

        if ($data->groupId === null) {
            return [CustomerGroup::guest(), null];
        }

        if (! $this->permissions->allows($actor, 'orders.edit_prices')) {
            throw new AuthorizationException(__('order_edit.errors.prices_forbidden'));
        }

        $group = CustomerGroup::query()->where('is_active', true)->find($data->groupId)
            ?? throw new SalesException(__('order_desk.manual.errors.group_unavailable'));

        return [$group, $group];
    }
}
