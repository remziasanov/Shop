<?php

declare(strict_types=1);

namespace App\Filament\Resources\PriceLists\Pages;

use App\Enums\ExportType;
use App\Filament\Resources\PriceLists\PriceListResource;
use App\Models\PriceList;
use App\Services\B2b\PriceLists\PriceListExporter;
use App\Services\B2b\PriceLists\PriceListImporter;
use App\Services\B2b\PriceLists\PriceListService;
use App\Services\Export\ExportManager;
use App\Support\AtomicRateLimiter;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * @property PriceList $record
 */
class EditPriceList extends EditRecord
{
    protected static string $resource = PriceListResource::class;

    public function getTitle(): string
    {
        return __('b2b.price_lists.edit_title', ['name' => $this->record->name]);
    }

    private const UPLOADS_PER_MINUTE = 6;

    private const MAX_KILOBYTES = 5120;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var PriceList $record */
        try {
            return app(PriceListService::class)->update(PriceListResource::actor(), $record, $data);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn (array $messages, string $key): array => ['data.'.$key => $messages])->all());
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->importAction(),
            $this->exportAction(),
            $this->sampleAction(),
            PriceListResource::deleteAction()->record($this->record),
        ];
    }

    private function importAction(): Action
    {
        return Action::make('import')
            ->label(__('b2b.price_lists.actions.import'))
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->visible(fn (): bool => Gate::allows('update', $this->record))
            ->modalDescription(__('b2b.price_lists.hints.import', ['rows' => PriceListImporter::MAX_FILE_ROWS]))
            ->schema([
                FileUpload::make('file')
                    ->label(__('b2b.price_lists.fields.file'))->helperText(__('b2b.price_lists.hints.file'))
                    ->storeFiles(false)
                    ->maxSize(self::MAX_KILOBYTES)
                    ->rules(['extensions:xlsx,csv'])
                    ->required(),
                Select::make('mode')
                    ->label(__('b2b.price_lists.fields.mode'))->helperText(__('b2b.price_lists.hints.mode'))
                    ->options([
                        PriceListImporter::MODE_UPSERT => __('b2b.price_lists.modes.upsert'),
                        PriceListImporter::MODE_REPLACE => __('b2b.price_lists.modes.replace'),
                    ])
                    ->default(PriceListImporter::MODE_UPSERT)
                    ->selectablePlaceholder(false)
                    ->required(),
            ])
            ->action(function (array $data): void {
                if (AtomicRateLimiter::hit('price-list-upload:'.Auth::id(), 60) > self::UPLOADS_PER_MINUTE) {
                    Notification::make()->warning()->title(__('b2b.price_lists.rate_limit'))->send();

                    throw new Halt;
                }

                /** @var TemporaryUploadedFile|array<TemporaryUploadedFile> $file */
                $file = $data['file'];
                $file = is_array($file) ? reset($file) : $file;
                $extension = strtolower($file->getClientOriginalExtension()) === 'csv' ? 'csv' : 'xlsx';
                $path = $file->storeAs(PriceListImporter::DIRECTORY, Str::random(40).'.'.$extension, PriceListImporter::DISK);
                $file->delete();

                try {
                    app(PriceListImporter::class)->start(PriceListResource::actor(), $this->record, (string) $path, (string) $data['mode']);
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title((string) collect($e->errors())->flatten()->first())->persistent()->send();

                    throw new Halt;
                }

                Notification::make()->success()->title(__('b2b.price_lists.queued'))->send();
            });
    }

    private function exportAction(): Action
    {
        return Action::make('export')
            ->label(__('b2b.price_lists.actions.export'))
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->action(function (): void {
                $export = app(ExportManager::class)->request(ExportType::ContractPriceList, ['price_list_id' => $this->record->id], PriceListResource::actor());

                if (app(ExportManager::class)->fileExists($export)) {
                    $this->redirect(route('admin.exports.download', $export));

                    return;
                }

                Notification::make()->success()->title(__('b2b.price_lists.export_queued'))->send();
            });
    }

    private function sampleAction(): Action
    {
        return Action::make('sample')
            ->label(__('b2b.price_lists.actions.sample'))
            ->color('gray')
            ->action(function (): BinaryFileResponse {
                $path = tempnam(sys_get_temp_dir(), 'pl');
                app(PriceListExporter::class)->sample((string) $path);

                return response()->download((string) $path, 'price-list-sample.xlsx')->deleteFileAfterSend();
            });
    }
}
