<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockReceipts\Pages;

use App\Exceptions\SalesException;
use App\Filament\Resources\StockReceipts\StockReceiptResource;
use App\Models\User;
use App\Services\Warehouse\ReceivingService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * A new draft gets its number at once (RC-02); the lines are added on the next page.
 */
class CreateStockReceipt extends CreateRecord
{
    protected static string $resource = StockReceiptResource::class;

    protected static bool $canCreateAnother = false;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            return app(ReceivingService::class)->create($data, [], $user);
        } catch (SalesException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            throw new Halt;
        }
    }

    protected function getRedirectUrl(): string
    {
        return StockReceiptResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
