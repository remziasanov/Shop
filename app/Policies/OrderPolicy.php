<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\OrderType;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Services\Customers\Companies\CompanyAccess;
use App\Settings\OrderDeskSettings;

/**
 * Requests (TZ 6.13, 25.4): view, change status / extend / comment (`orders.update`), export and delete (OR-07)
 * are separate permissions. Requests are created by customers; a staff member enters one by hand only while the feature
 * «Заказ вручную» is on (DO-01).
 */
class OrderPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'orders.view');
    }

    public function view(User $user, Order $order): bool
    {
        return $this->allows($user, 'orders.view');
    }

    /**
     * CA-28: the customer opens only requests that belong to the account (the cabinet answers 404 otherwise). Staff
     * permissions have nothing to do with it: the `customer` guard and the staff guard are separate (D-071).
     */
    public function viewAsCustomer(Customer $customer, Order $order): bool
    {
        // CO-04: an order of a company by membership and role; without companies, the own one.
        return app(CompanyAccess::class)->canSeeOrder($customer, $order);
    }

    /**
     * DO-01: the switch of the settings and `orders.create` (with `orders.view` to see the result).
     */
    public function create(User $user): bool
    {
        return app(OrderDeskSettings::class)->manual_order_enabled
            && $this->allows($user, 'orders.view')
            && $this->allows($user, 'orders.create');
    }

    /**
     * Status change, reservation extension and the manager comment.
     */
    public function update(User $user, Order $order): bool
    {
        return $this->allows($user, 'orders.update');
    }

    /**
     * PS-01: payment operations: the switch, `orders.payment` with `orders.view`, never an inquiry.
     */
    public function managePayment(User $user, Order $order): bool
    {
        return app(OrderDeskSettings::class)->payments_enabled
            && $order->type !== OrderType::Inquiry
            && $this->allows($user, 'orders.view')
            && $this->allows($user, 'orders.payment');
    }

    /**
     * OE-11: the order editor needs `orders.update` and `orders.edit_items`; whether the status allows it is
     * checked by `OrderEditor` (OE-01).
     */
    public function editItems(User $user, Order $order): bool
    {
        return $this->allows($user, 'orders.update') && $this->allows($user, 'orders.edit_items');
    }

    /**
     * OE-11: prices of positions and the manager's discount, on top of {@see editItems()}.
     */
    public function editPrices(User $user, Order $order): bool
    {
        return $this->editItems($user, $order) && $this->allows($user, 'orders.edit_prices');
    }

    /**
     * OE-12: «Создать заказ из заявки».
     */
    public function createFromInquiry(User $user, Order $order): bool
    {
        return $this->allows($user, 'orders.create_from_inquiry');
    }

    public function export(User $user): bool
    {
        return $this->allows($user, 'orders.export');
    }

    public function delete(User $user, Order $order): bool
    {
        return $this->allows($user, 'orders.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $this->allows($user, 'orders.delete');
    }

    // Deleting settles stock (D-051), so a restored request would no longer hold it: restore is not supported.
    public function restore(User $user, Order $order): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function forceDelete(User $user, Order $order): bool
    {
        return $this->allows($user, 'orders.delete');
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->allows($user, 'orders.delete');
    }
}
