<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Exceptions\LoyaltyException;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\Customer;
use App\Models\LoyaltyTransaction;
use App\Models\User;
use App\Services\Loyalty\LoyaltyAdjustments;
use App\Services\Loyalty\LoyaltyFeatures;
use App\Services\Loyalty\LoyaltyPayments;
use App\Services\Users\PermissionService;
use App\Settings\LoyaltySettings;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * Tab «Баллы» of a customer card (LP-30): the figures, the live lots, the journal and the manual operation. The right is
 * checked by the tab and again by the service.
 */
class LoyaltyRelationManager extends RelationManager
{
    protected static string $relationship = 'loyaltyTransactions';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return app(LoyaltyFeatures::class)->enabled() && app(PermissionService::class)->allowsCurrent('loyalty.view');
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('loyalty.admin.tab');
    }

    public function boot(): void
    {
        abort_unless(app(LoyaltyFeatures::class)->enabled() && app(PermissionService::class)->allowsCurrent('loyalty.view'), 403);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->description(fn (): Htmlable => $this->summary())
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['order:id,uuid,number', 'lot:id,order_id', 'lot.order:id,uuid,number'])
                ->select('loyalty_transactions.*')
                ->selectSub('select name from users where users.id = loyalty_transactions.user_id', 'staff_name')
                ->selectSub('select number from order_returns where order_returns.id = loyalty_transactions.order_return_id', 'return_number'))
            ->columns([
                TextColumn::make('created_at')->label(__('loyalty.admin.date'))->dateTime('d.m.Y H:i'),
                TextColumn::make('kind')->label(__('loyalty.admin.operation'))->state(fn (LoyaltyTransaction $record): string => $record->kind->label()),
                TextColumn::make('points')->label(__('loyalty.admin.points')),
                TextColumn::make('total_after')->label(__('loyalty.admin.total_after')),
                TextColumn::make('order_number')->label(__('loyalty.admin.order'))->placeholder('—')
                    ->state(fn (LoyaltyTransaction $record): ?string => $record->shownOrder()?->number)
                    ->url(fn (LoyaltyTransaction $record): ?string => ($order = $record->shownOrder()) === null ? null : OrderResource::getUrl('view', ['record' => $order->uuid])),
                TextColumn::make('return_number')->label(__('loyalty.admin.return'))->placeholder('—'),
                TextColumn::make('staff_name')->label(__('loyalty.admin.user'))->placeholder('—'),
                TextColumn::make('comment')->label(__('loyalty.admin.comment'))->placeholder('—')->wrap(),
            ])
            ->headerActions([
                Action::make('adjust')
                    ->label(__('loyalty.admin.adjust'))
                    ->modalDescription(__('help_actions.loyalty.points_adjust'))
                    ->visible(fn (): bool => auth()->user() instanceof User && app(LoyaltyAdjustments::class)->may(auth()->user()))
                    ->schema([
                        TextInput::make('points')->label(__('loyalty.admin.adjust_points'))->helperText(__('loyalty.admin.adjust_hint', ['max' => app(LoyaltySettings::class)->points_manual_max]))
                            ->numeric()->integer()->required(),
                        Textarea::make('reason')->label(__('loyalty.admin.reason'))->helperText(__('loyalty.admin.reason_hint'))->required()->maxLength(255),
                    ])
                    ->action(function (array $data): void {
                        $user = auth()->user();
                        abort_unless($user instanceof User, 403);

                        try {
                            app(LoyaltyAdjustments::class)->adjust($user, (int) $this->getOwnerRecord()->getKey(), (int) $data['points'], (string) $data['reason']);
                        } catch (LoyaltyException $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title(__('loyalty.admin.adjusted'))->send();
                    }),
            ])
            ->defaultSort('id', 'desc')
            ->paginated([50]);
    }

    private function summary(): Htmlable
    {
        $customer = $this->getOwnerRecord();
        assert($customer instanceof Customer);
        $view = app(LoyaltyPayments::class)->view($customer->id);
        $account = $customer->loyaltyAccount()->first();
        $lines = [__('loyalty.admin.summary', [
            'balance' => $view['balance'], 'pending' => $view['pending'], 'debt' => $view['debt'],
            'earned' => $account->earned_total ?? 0, 'spent' => $account->spent_total ?? 0,
        ])];
        $lots = $customer->loyaltyLots()->whereNull('closed_at')->orderByRaw('expires_at is null')->orderBy('expires_at')->orderBy('id')->limit(20)->get();

        foreach ($lots as $lot) {
            $lines[] = __('loyalty.admin.lot', [
                'remaining' => $lot->remaining,
                'from' => $lot->available_at->format('d.m.Y'),
                'until' => $lot->expires_at?->format('d.m.Y') ?? __('loyalty.admin.never'),
            ]);
        }

        return new HtmlString(implode('<br>', array_map(e(...), $lines)));
    }
}
