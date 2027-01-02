<?php

declare(strict_types=1);

namespace App\Filament\Resources\Referrals;

use App\Enums\ReferralStatus;
use App\Exceptions\LoyaltyException;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Referrals\Pages\ListReferrals;
use App\Filament\Support\EmptyState;
use App\Models\LoyaltyReferral;
use App\Models\User;
use App\Services\Loyalty\ReferralFeatures;
use App\Services\Loyalty\ReferralModeration;
use App\Services\Loyalty\ReferralRewards;
use App\Services\Users\PermissionService;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * «Приглашения» under «Продвижение» (LP-45): the list and the decisions. The rules and writes are in
 * ReferralModeration, which checks the right again.
 */
class ReferralResource extends Resource
{
    protected static ?string $model = LoyaltyReferral::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserPlus;

    protected static ?int $navigationSort = 46;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('promo_admin.navigation.group');
    }

    public static function getNavigationLabel(): string
    {
        return __('loyalty.referral.admin.plural');
    }

    public static function getModelLabel(): string
    {
        return __('loyalty.referral.admin.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('loyalty.referral.admin.plural');
    }

    public static function getNavigationBadge(): ?string
    {
        if (! app(ReferralFeatures::class)->sectionVisible() || ! app(PermissionService::class)->allowsCurrent('loyalty.view')) {
            return null;
        }

        $count = LoyaltyReferral::query()->where('status', ReferralStatus::Review->value)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'referrals')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['referrer:id,uuid,name', 'friend:id,uuid,name', 'order:id,uuid,number']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('referrer.name')->label(__('loyalty.referral.admin.referrer'))->placeholder('—')
                    ->url(fn (LoyaltyReferral $record): ?string => $record->referrer !== null && Gate::allows('view', $record->referrer) ? CustomerResource::getUrl('view', ['record' => $record->referrer]) : null),
                TextColumn::make('friend.name')->label(__('loyalty.referral.admin.friend'))->placeholder('—')
                    ->url(fn (LoyaltyReferral $record): ?string => $record->friend !== null && Gate::allows('view', $record->friend) ? CustomerResource::getUrl('view', ['record' => $record->friend]) : null),
                TextColumn::make('status')->label(__('loyalty.referral.admin.status'))->badge()
                    ->formatStateUsing(fn (ReferralStatus $state): string => $state->label()),
                TextColumn::make('reject_reason')->label(__('loyalty.referral.admin.reason'))->placeholder('—')
                    ->state(fn (LoyaltyReferral $record): ?string => $record->reject_reason?->label()),
                TextColumn::make('review_flags')->label(__('loyalty.referral.admin.flags'))->placeholder('—')
                    ->state(fn (LoyaltyReferral $record): ?string => ReferralRewards::flagList($record) === [] ? null : implode(', ', array_map(
                        fn (string $flag): string => __('loyalty.referral.flags.'.$flag), ReferralRewards::flagList($record)))),
                TextColumn::make('order.number')->label(__('loyalty.referral.admin.order'))->placeholder('—')
                    ->url(fn (LoyaltyReferral $record): ?string => $record->order !== null && Gate::allows('view', $record->order) ? OrderResource::getUrl('view', ['record' => $record->order]) : null),
                TextColumn::make('friend_points')->label(__('loyalty.referral.admin.friend_points')),
                TextColumn::make('referrer_points')->label(__('loyalty.referral.admin.referrer_points')),
                TextColumn::make('created_at')->label(__('loyalty.referral.admin.created_at'))->dateTime('d.m.Y H:i')->sortable(),
                TextColumn::make('qualified_at')->label(__('loyalty.referral.admin.qualified_at'))->dateTime('d.m.Y H:i')->placeholder('—'),
                TextColumn::make('rewarded_at')->label(__('loyalty.referral.admin.rewarded_at'))->dateTime('d.m.Y H:i')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('loyalty.referral.admin.status'))->options(ReferralStatus::options()),
                Filter::make('review')->label(__('loyalty.referral.admin.on_review'))->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('status', ReferralStatus::Review->value)),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label(__('loyalty.referral.admin.approve'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription(__('help_actions.loyalty.referral_approve'))
                    ->visible(fn (LoyaltyReferral $record): bool => $record->status === ReferralStatus::Review && Gate::allows('decide', $record))
                    ->action(fn (LoyaltyReferral $record) => self::run(fn (ReferralModeration $moderation, User $actor) => $moderation->approve($actor, $record->id))),
                Action::make('reject')
                    ->label(__('loyalty.referral.admin.reject'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('help_actions.loyalty.referral_reject'))
                    ->visible(fn (LoyaltyReferral $record): bool => in_array($record->status, [ReferralStatus::Registered, ReferralStatus::Review, ReferralStatus::Qualified], true) && Gate::allows('decide', $record))
                    ->action(fn (LoyaltyReferral $record) => self::run(fn (ReferralModeration $moderation, User $actor) => $moderation->reject($actor, $record->id))),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListReferrals::route('/')];
    }

    /**
     * @param  Closure(ReferralModeration, User): LoyaltyReferral  $decision
     */
    private static function run(Closure $decision): void
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        try {
            $referral = $decision(app(ReferralModeration::class), $actor);
        } catch (LoyaltyException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }

        Notification::make()->success()->title(__('loyalty.referral.admin.done', ['status' => $referral->status->label()]))->send();
    }
}
