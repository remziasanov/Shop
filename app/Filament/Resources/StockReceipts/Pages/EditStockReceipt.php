<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockReceipts\Pages;

use App\Enums\StockDocumentStatus;
use App\Exceptions\SalesException;
use App\Filament\Resources\StockReceipts\Actions\ReceiptActions;
use App\Filament\Resources\StockReceipts\StockReceiptResource;
use App\Models\StockReceipt;
use App\Models\User;
use App\Services\Warehouse\ReceivingService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * A draft: the header form, the lines below and the posting. The page remembers the `version` it shows; a change by
 * another staff member makes its next save fail with that name (RC-09).
 */
class EditStockReceipt extends EditRecord
{
    protected static string $resource = StockReceiptResource::class;

    #[Locked]
    public int $version = 1;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $receipt = $this->receipt();

        if ($receipt->status !== StockDocumentStatus::Draft) {
            $this->redirect(StockReceiptResource::getUrl('view', ['record' => $receipt]));

            return;
        }

        $this->version = $receipt->version;
    }

    /** The lines table changed the document: the version is read, never taken from the browser event. */
    #[On('receipt-changed')]
    public function linesChanged(): void
    {
        $this->record->refresh();
        $this->version = $this->receipt()->version;
    }

    protected function getHeaderActions(): array
    {
        return [
            ReceiptActions::post(fn (): int => $this->saveForPosting()),
            ReceiptActions::pdf(),
            ReceiptActions::delete(),
        ];
    }

    /** Posting uses what the form shows. */
    public function saveForPosting(): int
    {
        $user = Auth::user();

        if ($user instanceof User && $user->can('update', $this->receipt())) {
            $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
        }

        return $this->version;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var StockReceipt $record */
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            $saved = app(ReceivingService::class)->saveHeader($record->id, $data, $this->version, $user);
        } catch (SalesException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            throw new Halt;
        }

        $this->version = $saved->version;
        $this->dispatch('receipt-changed');

        return $saved;
    }

    private function receipt(): StockReceipt
    {
        /** @var StockReceipt $record */
        $record = $this->getRecord();

        return $record;
    }
}
