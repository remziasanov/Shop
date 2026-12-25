<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrderReturns\Pages;

use App\Filament\Resources\OrderReturns\Actions\ReturnActions;
use App\Filament\Resources\OrderReturns\OrderReturnResource;
use App\Filament\Resources\OrderReturns\Schemas\OrderReturnForm;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\User;
use App\Services\Returns\ReturnService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * A new draft for the order of `?order=`. An order that cannot be returned (RT-02) is a 404.
 */
class CreateOrderReturn extends CreateRecord
{
    protected static string $resource = OrderReturnResource::class;

    protected static bool $canCreateAnother = false;

    public function mount(): void
    {
        $this->authorizeAccess();

        $id = request()->query('order');
        $order = is_string($id) && ctype_digit($id) ? Order::query()->with('items')->find((int) $id) : null;

        abort_if($order === null || app(ReturnService::class)->blockReason($order) !== null, 404);

        $this->form->fill(OrderReturnForm::state($order));
    }

    public function getTitle(): string
    {
        return __('returns.create_title');
    }

    protected function handleRecordCreation(array $data): Model
    {
        return ReturnActions::run(fn (ReturnService $service, User $user): OrderReturn => $service->create((int) ($data['order_id'] ?? 0), $data, $user));
    }

    protected function getRedirectUrl(): string
    {
        return OrderReturnResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
