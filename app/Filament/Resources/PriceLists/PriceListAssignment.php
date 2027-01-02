<?php

declare(strict_types=1);

namespace App\Filament\Resources\PriceLists;

use App\Models\Customer;
use App\Models\PriceList;
use App\Models\User;
use App\Services\B2b\PriceLists\PriceListService;
use App\Services\Pricing\ContractPrices;
use App\Services\Users\PermissionService;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;

/**
 * CP-02, CP-08: «Прайс-лист по договору» on the customer card and the bulk action of the customer list. The service checks
 * `price_lists.assign` again.
 */
final class PriceListAssignment
{
    public static function visible(): bool
    {
        return app(ContractPrices::class)->enabled() && (app(PermissionService::class)->allowsCurrent('price_lists.view') || self::mayAssign());
    }

    public static function mayAssign(): bool
    {
        return app(ContractPrices::class)->enabled() && app(PermissionService::class)->allowsCurrent('price_lists.assign');
    }

    public static function listName(Customer $customer): string
    {
        $name = $customer->price_list_id === null ? null : PriceList::query()->whereKey($customer->price_list_id)->value('name');

        return $name === null ? __('b2b.price_lists.none_assigned') : (string) $name;
    }

    /**
     * @param  Closure(): Customer  $customer
     */
    public static function cardAction(Closure $customer): Action
    {
        return Action::make('assign_price_list')
            ->label(__('b2b.price_lists.actions.assign'))
            ->icon(Heroicon::OutlinedDocumentCurrencyDollar)
            ->visible(fn (): bool => self::mayAssign() && $customer()->anonymized_at === null)
            ->fillForm(fn (): array => ['price_list_id' => $customer()->price_list_id])
            ->schema([self::select()])
            ->action(function (array $data) use ($customer): void {
                self::assign([$customer()->id], $data);
                $customer()->refresh();
            });
    }

    public static function bulkAction(): BulkAction
    {
        return BulkAction::make('assign_price_list')
            ->label(__('b2b.price_lists.actions.assign_bulk'))
            ->icon(Heroicon::OutlinedDocumentCurrencyDollar)
            ->modalDescription(__('help_actions.customers.assign_price_list'))
            ->visible(fn (): bool => self::mayAssign())
            ->schema([self::select()])
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, array $data): void {
                self::assign(array_values(array_map(intval(...), $records->modelKeys())), $data);
            });
    }

    private static function select(): Select
    {
        return Select::make('price_list_id')
            ->label(__('b2b.price_lists.fields.price_list'))->helperText(__('b2b.price_lists.hints.price_list_id'))
            ->placeholder(__('b2b.price_lists.none_assigned'))
            ->options(fn (): array => PriceList::query()->orderBy('name')->pluck('name', 'id')->all())
            ->searchable();
    }

    /**
     * @param  list<int>  $customerIds
     * @param  array<string, mixed>  $data
     */
    private static function assign(array $customerIds, array $data): void
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        $changed = app(PriceListService::class)->assign($actor, $customerIds, filled($data['price_list_id'] ?? null) ? (int) $data['price_list_id'] : null);
        Notification::make()->success()->title(__('b2b.price_lists.assigned', ['count' => $changed]))->send();
    }
}
