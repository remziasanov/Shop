<?php

declare(strict_types=1);

namespace App\Filament\Resources\Exports\Pages;

use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Exports\ExportResource;
use App\Models\User;
use App\Services\Catalog\CategoryTree;
use App\Services\Export\CatalogExporter;
use App\Services\Export\ExportManager;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Throwable;

class ListExports extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = ExportResource::class;

    public static function helpPageId(): string
    {
        return 'list_exports';
    }

    public const TAB_STAFF = 'staff';

    public const TAB_CUSTOMERS = 'customers';

    /**
     * CX-13: «Выгрузки сотрудников» and, for administrators, «Выгрузки покупателей».
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        // A manager sees only their own exports: no tabs.
        if (! ExportResource::isAdministrator()) {
            return [];
        }

        return [
            self::TAB_STAFF => Tab::make(__('customer_export.admin.tab_staff'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNull('exports.customer_id')),
            self::TAB_CUSTOMERS => Tab::make(__('customer_export.admin.tab_customers'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotNull('exports.customer_id')),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return ExportResource::isAdministrator() ? self::TAB_STAFF : null;
    }

    public function table(Table $table): Table
    {
        return parent::table($table)->emptyStateActions([$this->newExportAction()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->newExportAction(),
        ];
    }

    /**
     * Start a catalog export and tell the user what happened.
     *
     * @param  array<string, mixed>  $filters
     */
    public static function start(array $filters, ?User $user, ExportType $type = ExportType::Catalog): void
    {
        try {
            $export = app(ExportManager::class)->request($type, $filters, $user);
        } catch (Throwable $e) {
            report($e);
            Notification::make()->danger()->title(__('export.notifications.failed'))->send();

            return;
        }

        if ($export->status === ExportStatus::Completed) {
            Notification::make()->success()
                ->title(__('export.notifications.ready', ['rows' => $export->rows]))
                ->body($type->holdsCertificateCodes()
                    ? __('certificates.export.ready_body', ['hours' => ExportManager::CODE_FILES_HOURS])
                    : __('export.notifications.ready_body', ['days' => config('shop.export_retention_days')]))
                ->actions([
                    Action::make('download')
                        ->label(__('export.notifications.download'))
                        ->button()
                        ->url(route('admin.exports.download', $export), shouldOpenInNewTab: true),
                ])
                ->send();

            return;
        }

        Notification::make()->success()
            ->title(__('export.notifications.queued'))
            ->body(__('export.notifications.queued_body', ['rows' => app(ExportManager::class)->count($type, $filters)]))
            ->send();
    }

    /** HN-12: the first action of the list, offered in the header and on the empty table. */
    private function newExportAction(): Action
    {
        return Action::make('new_export')
            ->label(__('export.resource.new'))
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->modalSubmitActionLabel(__('export.form.submit'))
            ->modalDescription(__('export.resource.retention', ['days' => config('shop.export_retention_days')]))
            ->schema([
                Select::make('category_id')
                    ->label(__('export.form.category'))
                    ->helperText(__('export.form.category_help'))
                    ->options(fn (): array => app(CategoryTree::class)->indentedOptions())
                    ->placeholder(__('export.form.category_placeholder'))
                    ->searchable()
                    ->native(false),
                Select::make('active')
                    ->label(__('export.form.active'))
                    ->options([
                        CatalogExporter::ACTIVE_ALL => __('export.form.active_all'),
                        CatalogExporter::ACTIVE_ONLY => __('export.form.active_active'),
                        CatalogExporter::INACTIVE_ONLY => __('export.form.active_inactive'),
                    ])
                    ->default(CatalogExporter::ACTIVE_ALL)
                    ->required()
                    ->native(false),
            ])
            ->action(function (array $data): void {
                $user = Auth::user();

                self::start([
                    'category_id' => filled($data['category_id'] ?? null) ? (int) $data['category_id'] : null,
                    'active' => (string) ($data['active'] ?? CatalogExporter::ACTIVE_ALL),
                ], $user instanceof User ? $user : null);
            });
    }
}
