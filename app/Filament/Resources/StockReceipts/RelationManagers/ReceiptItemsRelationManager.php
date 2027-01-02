<?php

declare(strict_types=1);

namespace App\Filament\Resources\StockReceipts\RelationManagers;

use App\Enums\StockDocumentStatus;
use App\Exceptions\ImportFileException;
use App\Exceptions\SalesException;
use App\Filament\Resources\StockReceipts\Pages\EditStockReceipt;
use App\Models\StockReceipt;
use App\Models\StockReceiptItem;
use App\Models\User;
use App\Services\Warehouse\ReceiptFileParser;
use App\Services\Warehouse\ReceivingService;
use App\Services\Warehouse\UnitSearch;
use App\Support\AtomicRateLimiter;
use App\Support\Money;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The lines of a receipt (RC-03, RC-04). A draft opened for editing can add, change and remove lines and load them from a
 * file; every write goes through {@see ReceivingService}. A view page and a posted document only show them.
 *
 * @property Schema $form
 */
class ReceiptItemsRelationManager extends RelationManager
{
    /** NF-111: files per minute and staff member. */
    private const FILES_PER_MINUTE = 10;

    protected static string $relationship = 'items';

    /** The version of the document the table last saw. */
    #[Locked]
    public int $version = 1;

    /** @var list<array<string, mixed>> the rows of the last file, waiting for «Добавить» */
    #[Locked]
    public array $fileRows = [];

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('receiving.lines');
    }

    public function mount(): void
    {
        parent::mount();
        $this->version = $this->receipt()->version;
    }

    /** The header form saved the document: the version is read, never taken from the browser event. */
    #[On('receipt-changed')]
    public function documentChanged(): void
    {
        $this->receipt()->refresh();
        $this->version = $this->receipt()->version;
    }

    public function isReadOnly(): bool
    {
        return ! $this->editable();
    }

    public function table(Table $table): Table
    {
        $money = fn (?string $state): ?string => $state === null ? null : Money::format(Money::fromRubles($state));

        return $table
            ->defaultSort('position')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('sku')->label(__('receiving.table.sku'))->searchable(),
                TextColumn::make('name')->label(__('receiving.table.name'))->wrap(),
                TextColumn::make('variant_label')->label(__('receiving.table.variant'))->placeholder('—')->wrap(),
                ...($this->editable() ? [
                    TextInputColumn::make('qty')
                        ->label(__('receiving.table.qty'))
                        ->inputMode('numeric')
                        ->updateStateUsing(fn (StockReceiptItem $record, mixed $state): mixed => $this->inline($record, 'qty', $state)),
                    TextInputColumn::make('price')
                        ->label(__('receiving.table.price'))
                        ->inputMode('decimal')
                        ->updateStateUsing(fn (StockReceiptItem $record, mixed $state): mixed => $this->inline($record, 'price', $state)),
                ] : [
                    TextColumn::make('qty')->label(__('receiving.table.qty'))->alignEnd(),
                    TextColumn::make('price')->label(__('receiving.table.price'))->formatStateUsing($money)->placeholder('—')->alignEnd(),
                ]),
                TextColumn::make('total')->label(__('receiving.table.total'))->formatStateUsing($money)->alignEnd(),
                ...($this->receipt()->status === StockDocumentStatus::Draft ? [] : [
                    TextColumn::make('applied_qty')->label(__('receiving.table.applied'))->alignEnd(),
                ]),
            ])
            ->headerActions([$this->addAction(), $this->fileAction(), $this->filePreviewAction(), $this->templateAction()])
            ->recordActions([$this->removeAction()])
            ->toolbarActions([BulkActionGroup::make([$this->removeManyAction()])]);
    }

    // ------------------------------------------------------------------

    private function addAction(): Action
    {
        return Action::make('addLine')
            ->label(__('receiving.actions.add_line'))
            ->icon(Heroicon::OutlinedPlus)
            ->visible(fn (): bool => $this->editable())
            ->schema([
                Select::make('unit')
                    ->label(__('receiving.fields.unit'))->helperText(__('receiving.hints.unit'))
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => app(UnitSearch::class)->search($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => app(UnitSearch::class)->title((string) $value))
                    ->required(),
                TextInput::make('qty')->label(__('receiving.table.qty'))->numeric()->integer()->minValue(1)->maxValue(ReceivingService::MAX_QTY)->default(1)->required(),
                TextInput::make('price')->label(__('receiving.table.price'))->helperText(__('receiving.hints.price'))->inputMode('decimal'),
            ])
            ->action(function (array $data): void {
                $unit = app(UnitSearch::class)->find((string) $data['unit']);

                if ($unit === null) {
                    Notification::make()->danger()->title(__('receiving.errors.unit'))->send();

                    throw new Halt;
                }

                $this->addLines([[
                    'product_id' => $unit->stockProductId(),
                    'variant_id' => $unit->stockVariantId(),
                    'qty' => $data['qty'],
                    'price' => $data['price'] ?? null,
                ]]);
            });
    }

    private function fileAction(): Action
    {
        return Action::make('fromFile')
            ->label(__('receiving.actions.from_file'))
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->color('gray')
            ->visible(fn (): bool => $this->editable())
            ->modalDescription(__('receiving.file.hint', ['rows' => ReceivingService::MAX_LINES]))
            ->modalSubmitActionLabel(__('receiving.file.read'))
            ->schema([
                FileUpload::make('file')
                    ->label(__('receiving.file.label'))
                    ->storeFiles(false)
                    ->maxSize((int) (ReceiptFileParser::MAX_BYTES / 1024))
                    ->rules(['extensions:xlsx,csv'])
                    ->required(),
            ])
            ->action(function (array $data): void {
                abort_unless($this->editable(), 403);

                if (AtomicRateLimiter::hit('warehouse-upload:'.Auth::id(), 60) > self::FILES_PER_MINUTE) {
                    Notification::make()->warning()->title(__('receiving.errors.rate_limit'))->send();

                    throw new Halt;
                }

                /** @var TemporaryUploadedFile|array<TemporaryUploadedFile> $file */
                $file = $data['file'];
                $file = is_array($file) ? reset($file) : $file;

                try {
                    $this->fileRows = app(ReceiptFileParser::class)->parse((string) $file->getRealPath());
                } catch (SalesException|ImportFileException $e) {
                    Notification::make()->danger()->title($e->getMessage())->persistent()->send();

                    throw new Halt;
                } finally {
                    $file->delete();
                }

                $this->replaceMountedTableAction('filePreview');
            });
    }

    private function filePreviewAction(): Action
    {
        return Action::make('filePreview')
            ->label(__('receiving.actions.file_preview'))
            ->color('gray')
            ->visible(fn (): bool => $this->editable() && $this->fileRows !== [])
            ->modalHeading(__('receiving.actions.file_preview'))
            ->modalWidth('5xl')
            ->modalContent(fn (): View => view('filament.receiving.file-preview', [
                'rows' => $this->fileRows,
                'valid' => count($this->validRows()),
                'invalid' => count($this->fileRows) - count($this->validRows()),
            ]))
            ->modalSubmitActionLabel(fn (): string => __('receiving.file.add', ['count' => count($this->validRows())]))
            ->extraModalFooterActions([
                Action::make('downloadErrors')
                    ->label(__('receiving.file.download_errors'))
                    ->color('gray')
                    ->visible(fn (): bool => count($this->validRows()) < count($this->fileRows))
                    ->action(fn (): BinaryFileResponse => $this->errorsFile()),
            ])
            ->action(function (): void {
                $rows = $this->validRows();

                if ($rows !== []) {
                    $this->addLines(array_map(fn (array $row): array => [
                        'product_id' => $row['product_id'],
                        'variant_id' => $row['variant_id'],
                        'qty' => $row['qty'],
                        'price' => $row['price'],
                    ], $rows));
                }

                $this->fileRows = [];
            });
    }

    private function templateAction(): Action
    {
        return Action::make('template')
            ->label(__('receiving.actions.template'))
            ->color('gray')
            ->link()
            ->visible(fn (): bool => $this->editable())
            ->action(function (): BinaryFileResponse {
                $path = (string) tempnam(sys_get_temp_dir(), 'receipt');
                app(ReceiptFileParser::class)->template($path);

                return response()->download($path, 'receipt-template.xlsx')->deleteFileAfterSend();
            });
    }

    private function removeAction(): Action
    {
        return Action::make('removeLine')
            ->label(__('receiving.actions.remove_line'))
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->visible(fn (): bool => $this->editable())
            ->requiresConfirmation()
            ->modalDescription(__('help_actions.warehouse.receipt_lines'))
            ->action(fn (StockReceiptItem $record) => $this->write(fn (ReceivingService $service, User $user): StockReceipt => $service->removeLines($this->receipt()->id, [$record->id], $this->version, $user)));
    }

    private function removeManyAction(): BulkAction
    {
        return BulkAction::make('removeLines')
            ->label(__('receiving.actions.remove_line'))
            ->color('danger')
            ->visible(fn (): bool => $this->editable())
            ->requiresConfirmation()
            ->modalDescription(__('help_actions.warehouse.receipt_lines'))
            ->action(fn (Collection $records) => $this->write(fn (ReceivingService $service, User $user): StockReceipt => $service->removeLines($this->receipt()->id, $records->modelKeys(), $this->version, $user)));
    }

    // ------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    private function validRows(): array
    {
        return array_values(array_filter($this->fileRows, fn (array $row): bool => $row['error'] === null));
    }

    private function errorsFile(): BinaryFileResponse
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'receipt');
        /** @var list<array{row: int, sku: string, qty_text: string, price_text: string, name: string|null, product_id: int|null, variant_id: int|null, qty: int|null, price: string|null, error: string|null}> $rows */
        $rows = $this->fileRows;
        app(ReceiptFileParser::class)->errors($rows, $path);

        return response()->download($path, 'receipt-errors.xlsx')->deleteFileAfterSend();
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function addLines(array $lines): void
    {
        $this->write(function (ReceivingService $service, User $user) use ($lines): StockReceipt {
            ['receipt' => $receipt, 'warnings' => $warnings] = $service->addLines($this->receipt()->id, $lines, $this->version, $user);

            if ($warnings !== []) {
                Notification::make()->warning()->title(__('receiving.warnings.merged'))->body(implode("\n", array_slice($warnings, 0, 10)))->persistent()->send();
            }

            return $receipt;
        });
    }

    /**
     * @return mixed the stored state, or `['error' => message]`
     */
    private function inline(StockReceiptItem $item, string $field, mixed $state): mixed
    {
        $user = Auth::user();

        if (! $user instanceof User || ! $this->editable()) {
            return ['error' => __('receiving.errors.forbidden')];
        }

        try {
            $receipt = app(ReceivingService::class)->updateLine($this->receipt()->id, $item->id, [$field => $state], $this->version, $user);
        } catch (SalesException $e) {
            return ['error' => $e->getMessage()];
        }

        $this->changed($receipt);

        return $item->fresh()?->getAttribute($field);
    }

    /**
     * @param  Closure(ReceivingService, User): StockReceipt  $work
     */
    private function write(Closure $work): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $this->editable(), 403);

        try {
            $receipt = $work(app(ReceivingService::class), $user);
        } catch (SalesException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            throw new Halt;
        }

        $this->changed($receipt);
    }

    private function changed(StockReceipt $receipt): void
    {
        $this->version = $receipt->version;
        $this->dispatch('receipt-changed');
    }

    private function editable(): bool
    {
        return $this->pageClass === EditStockReceipt::class
            && $this->receipt()->status === StockDocumentStatus::Draft
            && Gate::allows('update', $this->receipt());
    }

    private function receipt(): StockReceipt
    {
        /** @var StockReceipt $owner */
        $owner = $this->getOwnerRecord();

        return $owner;
    }
}
