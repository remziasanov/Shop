<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Support;

use App\Models\Product;
use App\Models\User;
use App\Services\Bundles\BundleBulkDiscount;
use App\Services\Bundles\BundleFeatures;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * BN-51: «Задать скидку комплекта, %» on the selected products (`prices.bulk`), only while bundles are on.
 */
class BundleDiscountBulkAction extends BulkAction
{
    public static function getDefaultName(): ?string
    {
        return 'bundle_discount';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('bundles.admin.bulk_discount'))
            ->icon(Heroicon::OutlinedReceiptPercent)
            ->visible(fn (): bool => app(BundleFeatures::class)->enabled() && Gate::allows('changePrices', Product::class))
            ->modalDescription(__('help_actions.products.bulk_bundle_discount'))
            ->fetchSelectedRecords(false)
            ->deselectRecordsAfterCompletion()
            ->schema([
                TextInput::make('percent')
                    ->label(__('bundles.admin.discount_percent'))
                    ->helperText(__('bundles.admin.bulk_discount_hint'))
                    ->required()
                    ->maxLength(6)
                    ->regex('/^\d{1,2}([.,]\d{1,2})?$/'),
            ])
            ->action(function (HasTable $livewire, array $data): void {
                abort_unless(app(BundleFeatures::class)->enabled() && Gate::allows('changePrices', Product::class), 403);

                $ids = array_values($livewire->getSelectedTableRecords(false)->map(fn (mixed $id): int => (int) $id)->all());

                if (count($ids) > BundleBulkDiscount::LIMIT) {
                    Notification::make()->danger()->title(__('admin_pricing.bulk.too_many', ['max' => BundleBulkDiscount::LIMIT]))->send();

                    return;
                }

                $actor = Auth::user();
                $result = app(BundleBulkDiscount::class)->apply($ids, (string) $data['percent'], $actor instanceof User ? $actor : abort(403));

                Notification::make()->success()->title(__('bundles.admin.bulk_discount_done', $result))->send();
            });
    }
}
