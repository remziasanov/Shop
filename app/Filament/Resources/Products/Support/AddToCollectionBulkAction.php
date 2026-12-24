<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Support;

use App\Enums\CollectionMode;
use App\Models\Collection;
use App\Models\Product;
use App\Models\User;
use App\Services\Collections\CollectionSaver;
use App\Services\Users\PermissionService;
use App\Settings\ContentSettings;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * «Добавить в подборку» (CL-03, CL-26): rights `products.bulk` and `collections.update`, manual collections only.
 */
class AddToCollectionBulkAction extends BulkAction
{
    public static function getDefaultName(): ?string
    {
        return 'add_to_collection';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('collections.admin.bulk_add'))
            ->icon(Heroicon::OutlinedRectangleStack)
            ->modalHeading(__('collections.admin.bulk_add'))
            ->visible(fn (): bool => self::mayAdd())
            ->fetchSelectedRecords(false)
            ->deselectRecordsAfterCompletion()
            ->schema([
                Select::make('collection_id')
                    ->label(__('collections.admin.fields.collection'))
                    ->options(fn (): array => Collection::query()->where('mode', CollectionMode::Manual->value)->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->native(false)
                    ->required(),
            ])
            ->action(function (HasTable $livewire, array $data): void {
                abort_unless(self::mayAdd(), 403);

                $collection = Collection::query()->find((int) ($data['collection_id'] ?? 0));

                if ($collection === null) {
                    return;
                }

                try {
                    $result = app(CollectionSaver::class)->addProducts($collection, array_map('intval', $livewire->getSelectedTableRecords(false)->all()));
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                $body = $result['over_limit'] > 0 ? __('collections.admin.bulk_over_limit', ['count' => $result['over_limit'], 'max' => CollectionSaver::MAX_PRODUCTS]) : null;
                Notification::make()->success()->title(__('collections.admin.bulk_done', ['added' => $result['added'], 'skipped' => $result['skipped']]))->body($body)->send();
            });
    }

    private static function mayAdd(): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && app(ContentSettings::class)->collections_enabled
            && Gate::allows('bulk', Product::class)
            && app(PermissionService::class)->allows($user, 'collections.update');
    }
}
