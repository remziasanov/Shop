<?php

declare(strict_types=1);

namespace App\Filament\Resources\Imports\Pages;

use App\Enums\ExchangeFormat;
use App\Enums\ImportField;
use App\Enums\ImportMode;
use App\Enums\ImportStatus;
use App\Enums\MediaSource;
use App\Exceptions\ImportBusyException;
use App\Exceptions\ImportFileException;
use App\Exceptions\ImportRefusedException;
use App\Filament\Resources\Exchange\ExchangeSources\ExchangeSourceResource;
use App\Filament\Resources\Imports\ImportResource;
use App\Models\CustomerGroup;
use App\Models\Import;
use App\Models\PriceList;
use App\Models\User;
use App\Services\Delivery\Measure;
use App\Services\Import\ColumnMapper;
use App\Services\Import\ImportAnalyzer;
use App\Services\Import\ImportOptions;
use App\Services\Import\ImportRunner;
use App\Services\Import\ImportWizard;
use App\Services\Import\PriceListImportAccess;
use App\Services\Integrations\Exchange\ExchangeFeatures;
use App\Services\Integrations\Exchange\ExchangeImports;
use App\Services\Integrations\Exchange\ExchangeSources;
use App\Services\Pricing\ContractPrices;
use App\Support\Money;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

/**
 * Import wizard (IM-01…IM-06). One page, three steps derived from the status of the import record:
 * uploaded → «Сопоставление», analyzing/analyzed → «Проверка»; started imports continue on the view page.
 * Everything the client sends is re-validated on the server ({@see ImportWizard}).
 *
 * @property-read Schema $form
 */
class CreateImport extends Page
{
    protected static string $resource = ImportResource::class;

    protected string $view = 'filament.resources.imports.wizard';

    /** Seconds after which «Проверить сейчас» is offered when the queue does not analyze the file. */
    public const ANALYZE_FALLBACK_SECONDS = 30;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    #[Locked]
    public ?int $importId = null;

    public ?string $sheet = null;

    /** @var list<string> */
    public array $sheetNames = [];

    /** @var list<string> */
    public array $headers = [];

    /** @var array<int, list<string>> */
    public array $samples = [];

    /** @var array<int, string> */
    public array $mapping = [];

    /** @var list<string> */
    public array $mappingWarnings = [];

    /** @var array<string, mixed> */
    public array $options = [];

    public bool $confirmFullSync = false;

    #[Locked]
    public ?int $fullSyncCount = null;

    public ?string $columnsError = null;

    /** The last import {@see currentImport()} read in this request (not a part of the component state). */
    private ?Import $resolved = null;

    public function getTitle(): string
    {
        return __('import_ui.wizard.title');
    }

    public function mount(): void
    {
        abort_unless(ImportResource::canCreate(), 403);

        $this->options = ImportOptions::fromArray(null)->toArray();
        $this->form->fill(['media_source' => MediaSource::None->value]);

        $id = request()->query('import');
        $import = is_numeric($id) ? Import::query()->find((int) $id) : null;

        if ($import !== null && Gate::allows('view', $import) && ExchangeImports::isAutomatic($import)) {
            $this->redirect(ImportResource::getUrl('view', ['record' => $import]));

            return;
        }

        if ($import !== null && Gate::allows('view', $import)) {
            $this->importId = $import->id;
            $this->enterStep($import);
        }
    }

    public function form(Schema $schema): Schema
    {
        $wizard = app(ImportWizard::class);
        $maxKb = max(1, intdiv($wizard->maxUploadBytes(), 1024));

        return $schema
            ->statePath('data')
            ->components([
                FileUpload::make('file')
                    ->label(__('import_ui.file.file'))
                    ->helperText(__('import_ui.hints.file').' '.$wizard->limitsHint())
                    ->disk(ImportWizard::DISK)
                    ->directory(ImportWizard::UPLOAD_DIRECTORY)
                    ->visibility('private')
                    ->acceptedFileTypes(ImportWizard::FILE_MIMES)
                    ->maxSize($maxKb)
                    ->storeFileNamesIn('original_name')
                    ->getUploadedFileNameForStorageUsing(fn (TemporaryUploadedFile $file): string => Str::random(40).'.'.strtolower($file->getClientOriginalExtension()))
                    ->rules([
                        fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                            if ($value instanceof UploadedFile && ! ImportWizard::hasAcceptedExtension($value->getClientOriginalName())) {
                                $fail(__('import_ui.upload_errors.extension'));
                            }
                        },
                    ])
                    ->required()
                    ->validationMessages(['required' => __('import_ui.upload_errors.required')]),
                Hidden::make('original_name'),
                Radio::make('media_source')
                    ->label(__('import_ui.file.photos_source'))
                    ->helperText(__('import_ui.hints.media_source'))
                    ->options([
                        MediaSource::None->value => __('import_ui.file.source_none'),
                        MediaSource::Zip->value => __('import_ui.file.source_zip'),
                        MediaSource::ServerDir->value => __('import_ui.file.source_server_dir'),
                    ])
                    ->default(MediaSource::None->value)
                    ->live()
                    ->required(),
                FileUpload::make('media_zip')
                    ->label(__('import_ui.file.zip'))
                    ->helperText(__('import_ui.hints.media_zip').' '.$wizard->limitsHint())
                    ->disk(ImportWizard::DISK)
                    ->directory(ImportWizard::UPLOAD_DIRECTORY)
                    ->visibility('private')
                    ->acceptedFileTypes(ImportWizard::ZIP_MIMES)
                    ->maxSize($maxKb)
                    ->getUploadedFileNameForStorageUsing(fn (TemporaryUploadedFile $file): string => Str::random(40).'.zip')
                    ->rules([
                        fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                            if ($value instanceof UploadedFile && ! ImportWizard::isZipName($value->getClientOriginalName())) {
                                $fail(__('import_ui.upload_errors.zip_extension'));
                            }
                        },
                    ])
                    ->visible(fn (Get $get): bool => $get('media_source') === MediaSource::Zip->value)
                    ->required(fn (Get $get): bool => $get('media_source') === MediaSource::Zip->value),
                Select::make('media_server_entry')
                    ->label(__('import_ui.file.server_entry'))
                    ->helperText(fn (): string => __('import_ui.hints.media_server_entry').($wizard->serverMediaEntries() === [] ? ' '.__('import_ui.hints.media_server_entry_empty') : ''))
                    ->options(fn (): array => $wizard->serverMediaEntries())
                    ->native(false)
                    ->visible(fn (Get $get): bool => $get('media_source') === MediaSource::ServerDir->value)
                    ->required(fn (Get $get): bool => $get('media_source') === MediaSource::ServerDir->value),
            ]);
    }

    // ------------------------------------------------------------------ state

    public function currentImport(): ?Import
    {
        if ($this->importId === null) {
            return null;
        }

        $import = Import::query()->find($this->importId);

        if ($import === null || Gate::denies('view', $import) || ExchangeImports::isAutomatic($import)) {
            return null;
        }

        return $this->resolved = $import;
    }

    /**
     * The import already read for this render, so the exchange adds no query to the wizard (NF-173, NF-176).
     */
    private function renderedImport(): ?Import
    {
        return $this->resolved !== null && $this->resolved->id === $this->importId ? $this->resolved : $this->currentImport();
    }

    /**
     * 'file' | 'mapping' | 'check'
     */
    public function step(): string
    {
        $import = $this->currentImport();

        if ($import === null) {
            return 'file';
        }

        return $import->status === ImportStatus::Uploaded ? 'mapping' : 'check';
    }

    /**
     * @return array<string, string>
     */
    public function targetOptions(): array
    {
        // IX-07: the price types of a CommerceML file are assigned to the retail price or to a customer group.
        $source = $this->renderedImport()?->exchangeSource;
        $groups = $source?->format === ExchangeFormat::CommerceMl ? CustomerGroup::query()->ordered()->pluck('code')->all() : [];

        // CP-11, NF-174: price list targets only for a staff member who may manage price lists.
        $user = Auth::user();
        $mayLists = app(ContractPrices::class)->enabled() && app(PriceListImportAccess::class)->allowsUser($user instanceof User ? $user : null);
        $lists = $source?->format === ExchangeFormat::CommerceMl && $mayLists ? PriceList::query()->orderBy('code')->pluck('code')->all() : [];

        return app(ImportWizard::class)->targetOptions($this->headers, $this->mapping, $groups, $lists, $mayLists);
    }

    /**
     * IX-06: the note shown while an automatic import holds the only import slot.
     */
    public function autoImportNote(): ?string
    {
        if (! app(ExchangeFeatures::class)->seen()) {
            return null;
        }

        $running = app(ExchangeImports::class)->running();

        return $running === null ? null : __('integrations.exchange.auto_running', ['name' => (string) $running->exchangeSource?->name]);
    }

    public function isSourceSample(): bool
    {
        return $this->renderedImport()?->exchange_source_id !== null;
    }

    /**
     * Warnings for duplicated targets of the current (unsaved) mapping.
     *
     * @return list<string>
     */
    public function liveMappingWarnings(): array
    {
        $mapper = app(ColumnMapper::class);
        $input = [];

        foreach ($this->headers as $index => $_) {
            $input[$index] = ($this->mapping[$index] ?? '') === '' ? null : $this->mapping[$index];
        }

        return $mapper->dedupe($input, $this->headers)->warnings($this->headers);
    }

    public function canUseFullSync(): bool
    {
        return Gate::allows('useFullSync', Import::class);
    }

    /**
     * @return array<string, string>
     */
    public function modeOptions(): array
    {
        $options = ImportMode::options();

        if (! $this->canUseFullSync()) {
            unset($options[ImportMode::FullSync->value]);
        }

        return $options;
    }

    public function fullSyncAffected(Import $import): int
    {
        return $this->fullSyncCount ??= app(ImportRunner::class)->fullSyncAffectedCount($import);
    }

    /**
     * Columns of the preview table: mapped catalog fields in file order, characteristics in one column.
     *
     * @return list<array{field: string, label: string}>
     */
    public function previewColumns(Import $import): array
    {
        $headers = $import->analysis['headers'] ?? [];
        $columns = [];
        $hasAttributes = false;
        $hasOptions = false;

        foreach ($import->mapping ?? [] as $index => $target) {
            if ($target === null || $target === '') {
                continue;
            }

            if (ImportField::attributeName($target) !== null) {
                $hasAttributes = true;

                continue;
            }

            if (ImportField::optionName($target) !== null) {
                $hasOptions = true;

                continue;
            }

            $header = $headers[$index] ?? null;
            $columns[] = [
                'field' => $target,
                'label' => is_string($header) && $header !== '' ? $header : (ImportField::tryFrom($target)?->label() ?? $target),
            ];
        }

        if ($hasOptions) {
            $columns[] = ['field' => 'options', 'label' => __('admin_variants.import.options_column')];
        }

        if ($hasAttributes) {
            $columns[] = ['field' => 'attributes', 'label' => __('import_ui.check.attributes')];
        }

        return $columns;
    }

    /**
     * Text of one preview cell: the normalized value in display units (rubles, grams or kilograms, centimetres), or
     * the raw cell text when the value was rejected.
     *
     * @param  array<string, mixed>  $row
     */
    public function formatCell(string $field, array $row): string
    {
        if ($field === 'attributes' || $field === 'options') {
            $parts = [];

            foreach ($row[$field] ?? [] as $attribute) {
                if (is_array($attribute)) {
                    $parts[] = trim((string) ($attribute['name'] ?? '').': '.(string) ($attribute['value'] ?? ''), ': ');
                }
            }

            return implode('; ', $parts);
        }

        $priceColumn = ImportField::priceColumnTarget($field);

        if ($priceColumn !== null) {
            return $this->formatPriceColumn($field, $priceColumn, $row);
        }

        $measure = ImportField::tryFrom($field)?->isMeasure() === true;

        // `values.dimensions` is one triple for the whole row, filled from the side columns or from «Габариты»: an empty
        // measure cell stays empty instead of showing what another column gave.
        if ($measure && trim((string) ($row['raw'][$field] ?? '')) === '') {
            return '';
        }

        // A measure column never falls back to `values`: `values.dimensions` is millimetres or false, not the cell.
        $normalized = $measure ? null : ($row['values'][$field] ?? null);
        $value = $this->formatUnits($field, $row['values'] ?? []) ?? $normalized ?? $row['raw'][$field] ?? null;

        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? __('export.yes') : __('export.no'),
            is_array($value) => implode(', ', array_map(fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $value)),
            is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /**
     * Prices are analysed in kopecks and measures in grams and millimetres (under `weight_g` and `dimensions`). Null
     * means there is nothing to convert: another column, or a rejected or erased value.
     *
     * @param  array<string, mixed>  $values
     */
    private function formatUnits(string $field, array $values): ?string
    {
        $column = ImportField::tryFrom($field);

        if (in_array($column, [ImportField::Price, ImportField::CostPrice, ImportField::OldPrice], true)) {
            return is_int($values[$field] ?? null) ? Money::format($values[$field]) : null;
        }

        if ($column === ImportField::Weight) {
            return is_int($values['weight_g'] ?? null) ? Measure::formatWeight($values['weight_g']) : null;
        }

        if ($column === null || ! $column->isMeasure() || ! is_array($values['dimensions'] ?? null)) {
            return null;
        }

        [$length, $width, $height] = $values['dimensions'];

        if ($column === ImportField::Dimensions) {
            return Measure::formatDimensions($length, $width, $height);
        }

        $side = match ($column) {
            ImportField::Length => $length,
            ImportField::Width => $width,
            default => $height,
        };

        return __('delivery.units.cm', ['value' => str_replace('.', ',', (string) Measure::cmFromMm($side))]);
    }

    /**
     * A customer group or price list column: its value is an entry of `values.group_prices`; a rejected cell shows the
     * text kept in the row error (it has no entry, or a GP-14 tier has one).
     *
     * @param  array{code: string, qty: int, list: bool}  $target
     * @param  array<string, mixed>  $row
     */
    private function formatPriceColumn(string $field, array $target, array $row): string
    {
        // A rejected cell keeps its text, also a tier that passed parsing but broke GP-14 (it still has a `set` entry).
        foreach ($row['errors'] ?? [] as $error) {
            if (($error['field'] ?? '') === $field) {
                return (string) ($error['value'] ?? '');
            }
        }

        foreach ($row['values']['group_prices'] ?? [] as $entry) {
            if ($entry['code'] === $target['code'] && $entry['qty'] === $target['qty'] && ($entry['list'] ?? false) === $target['list']) {
                return match ($entry['op']) {
                    'set' => Money::format($entry['price']),
                    'delete' => __('admin_group_prices.import.delete_marker'),
                    default => '',
                };
            }
        }

        return '';
    }

    public function analysisIsStuck(Import $import): bool
    {
        return $import->status === ImportStatus::Analyzing
            && $import->last_activity_at !== null
            && $import->last_activity_at->lte(now()->subSeconds(self::ANALYZE_FALLBACK_SECONDS));
    }

    // ------------------------------------------------------------------ step 1: file

    public function uploadFile(): void
    {
        abort_unless(ImportResource::canCreate(), 403);

        $state = $this->form->getState();

        $file = $this->firstValue($state['file'] ?? null);
        $source = MediaSource::tryFrom((string) ($state['media_source'] ?? '')) ?? MediaSource::None;

        if ($file === null) {
            throw ValidationException::withMessages(['data.file' => __('import_ui.upload_errors.required')]);
        }

        $name = $this->firstValue($state['original_name'] ?? $this->data['original_name'] ?? null) ?? basename($file);
        $user = Auth::user();

        try {
            $import = app(ImportWizard::class)->createImport(
                $user instanceof User ? $user : abort(403),
                $file,
                $name,
                $source,
                $source === MediaSource::Zip ? $this->firstValue($state['media_zip'] ?? null) : null,
                $source === MediaSource::ServerDir ? $this->firstValue($state['media_server_entry'] ?? null) : null,
            );
        } catch (ImportFileException $e) {
            $this->addError('data.file', $e->getMessage());

            return;
        }

        $this->importId = $import->id;
        $this->enterStep($import);
        $this->js("history.replaceState(null, '', '".ImportResource::getUrl('create').'?import='.$import->id."')");
    }

    // ------------------------------------------------------------------ step 2: mapping

    public function updatedSheet(): void
    {
        $import = $this->currentImport();

        if ($import === null || $import->status !== ImportStatus::Uploaded) {
            return;
        }

        $this->loadColumns($import, $this->sheet, false);
    }

    public function updatedMapping(): void
    {
        // The warnings of the automatic mapping are replaced by the live ones as soon as the user edits it.
        $this->mappingWarnings = [];
        $this->resetErrorBag('mapping');
    }

    public function saveMapping(): void
    {
        $this->resetErrorBag();

        $import = $this->currentImport() ?? abort(404);
        $user = Auth::user();

        if ($import->status !== ImportStatus::Uploaded) {
            $this->notifyWrongState();

            return;
        }

        // IX-02: the mapping made on the sample of an exchange source belongs to the source.
        if ($import->exchange_source_id !== null) {
            try {
                app(ExchangeSources::class)->saveMapping($user instanceof User ? $user : abort(403), $import, $this->sheet, $this->mapping);
            } catch (ImportFileException $e) {
                $this->addError('mapping', $e->getMessage());

                return;
            }

            Notification::make()->success()->title(__('integrations.exchange.notifications.mapping_saved'))->send();
            $this->redirect(ExchangeSourceResource::getUrl('index'));

            return;
        }

        try {
            $wizard = app(ImportWizard::class);
            $import = $wizard->saveMapping($import, $user instanceof User ? $user : abort(403), $this->sheet, $this->mapping, $this->options);
            $wizard->startAnalysis($import);
        } catch (ImportFileException $e) {
            $this->addError('mapping', $e->getMessage());

            return;
        }

        $this->fullSyncCount = null;
        $this->confirmFullSync = false;
    }

    // ------------------------------------------------------------------ step 3: check

    public function backToMapping(): void
    {
        $import = $this->currentImport() ?? abort(404);

        if (! app(ImportWizard::class)->isEditable($import)) {
            $this->notifyWrongState();

            return;
        }

        $import = app(ImportWizard::class)->reopenMapping($import);
        $this->fullSyncCount = null;
        $this->enterStep($import);
    }

    /**
     * Queue does not run the analysis (no cron): do it in this request.
     */
    public function analyzeNow(): void
    {
        $import = $this->currentImport() ?? abort(404);

        if (! $this->analysisIsStuck($import)) {
            return;
        }

        try {
            app(ImportAnalyzer::class)->analyze($import);
        } catch (ImportFileException) {
            // Stored on the import as a user-facing message.
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function startImport(): void
    {
        abort_unless(ImportResource::canCreate(), 403);

        $this->resetErrorBag();

        $import = $this->currentImport() ?? abort(404);

        if ($import->status !== ImportStatus::Analyzed) {
            $this->notifyWrongState();

            return;
        }

        if ($import->mode === ImportMode::FullSync) {
            if (Gate::denies('useFullSync', Import::class)) {
                Notification::make()->danger()->title(__('import_ui.mapping.full_sync_forbidden'))->send();

                return;
            }

            if (! $this->confirmFullSync) {
                $this->addError('confirmFullSync', __('import_ui.check.full_sync_required'));

                return;
            }
        }

        try {
            $actor = auth()->user();

            app(ImportRunner::class)->start($import, $actor instanceof User ? $actor : abort(403));
        } catch (ImportBusyException|ImportRefusedException $e) {
            Notification::make()->warning()->title($e->getMessage())->send();

            return;
        } catch (\LogicException) {
            $this->notifyWrongState();

            return;
        }

        $this->redirect(ImportResource::getUrl('view', ['record' => $import]), navigate: false);
    }

    // ------------------------------------------------------------------ internals

    /**
     * Prepare the component for the step the import is in.
     */
    private function enterStep(Import $import): void
    {
        if (($import->status->isFinished() && $import->started_at !== null) || in_array($import->status, [ImportStatus::Queued, ImportStatus::Processing], true)) {
            $this->redirect(ImportResource::getUrl('view', ['record' => $import]));

            return;
        }

        $this->options = $import->importOptions()->toArray();

        if (! $this->canUseFullSync() && $import->importOptions()->mode === ImportMode::FullSync) {
            $this->options['mode'] = ImportMode::CreateUpdate->value;
        }

        if ($import->status === ImportStatus::Uploaded) {
            try {
                $this->sheetNames = app(ImportWizard::class)->sheets($import);
            } catch (ImportFileException $e) {
                $this->sheetNames = [];
                $this->columnsError = $e->getMessage();

                return;
            }

            $this->loadColumns($import, $import->sheet, true);
        }
    }

    private function loadColumns(Import $import, ?string $sheet, bool $useSavedMapping): void
    {
        $this->columnsError = null;

        try {
            $columns = app(ImportWizard::class)->columns($import, $sheet, 3, $useSavedMapping);
        } catch (ImportFileException $e) {
            $this->headers = [];
            $this->samples = [];
            $this->mapping = [];
            $this->mappingWarnings = [];
            $this->columnsError = $e->getMessage();

            return;
        }

        $this->sheet = $sheet;
        $this->headers = $columns['headers'];
        $this->samples = $columns['samples'];
        $this->mapping = $columns['mapping'];
        $this->mappingWarnings = $columns['warnings'];
    }

    private function notifyWrongState(): void
    {
        Notification::make()->warning()->title(__('import_ui.notifications.wrong_state'))->send();
    }

    private function firstValue(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = reset($value);
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
