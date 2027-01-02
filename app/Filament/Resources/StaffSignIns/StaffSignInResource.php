<?php

declare(strict_types=1);

namespace App\Filament\Resources\StaffSignIns;

use App\Enums\StaffSignInChannel;
use App\Enums\StaffSignInResult;
use App\Filament\Resources\StaffSignIns\Pages\ListStaffSignIns;
use App\Filament\Support\EmptyState;
use App\Models\StaffSignIn;
use App\Models\User;
use App\Services\Users\PermissionService;
use App\Services\Users\StaffLoginLockout;
use App\Settings\SecuritySettings;
use App\Support\DeviceLabel;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * «Система → Журнал входов» (LJ-06, `staff_sign_ins.view`). Read only; in the menu once the journal was ever switched
 * on (LJ-01).
 */
class StaffSignInResource extends Resource
{
    protected static ?string $model = StaffSignIn::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFingerPrint;

    protected static ?string $slug = 'staff-sign-ins';

    protected static ?int $navigationSort = 111;

    public static function canViewAny(): bool
    {
        return app(SecuritySettings::class)->sign_in_journal_seen
            && app(PermissionService::class)->allowsCurrent('staff_sign_ins.view');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.system');
    }

    public static function getNavigationLabel(): string
    {
        return __('security.journal.title');
    }

    public static function getModelLabel(): string
    {
        return __('security.journal.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('security.journal.title');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'staff_sign_ins')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user:id,name,email,role_id'))
            ->columns([
                TextColumn::make('created_at')->label(__('security.journal.time'))->dateTime()->sortable(),
                TextColumn::make('user.name')->label(__('security.journal.user'))->placeholder(__('security.journal.unknown_login')),
                TextColumn::make('result')
                    ->label(__('security.journal.result'))
                    ->formatStateUsing(fn (StaffSignIn $record): string => $record->result->label().($record->reason === null ? '' : ' ('.$record->reason->label().')'))
                    ->badge()
                    ->color(fn (StaffSignIn $record): string => match ($record->result) {
                        StaffSignInResult::Success => 'success',
                        StaffSignInResult::Failed => 'danger',
                        StaffSignInResult::Locked => 'warning',
                    }),
                TextColumn::make('method')->label(__('security.journal.method'))->formatStateUsing(fn (StaffSignIn $record): string => $record->method?->label() ?? ''),
                TextColumn::make('channel')->label(__('security.journal.channel'))->formatStateUsing(fn (StaffSignIn $record): string => $record->channel->label()),
                TextColumn::make('ip')->label(__('security.journal.ip'))->placeholder('—'),
                TextColumn::make('user_agent')
                    ->label(__('security.journal.device'))
                    ->formatStateUsing(fn (?string $state): string => DeviceLabel::of($state))
                    ->tooltip(fn (StaffSignIn $record): ?string => $record->user_agent),
                TextColumn::make('new_device')
                    ->label('')
                    ->formatStateUsing(fn (bool $state): string => $state ? __('security.journal.new_device') : '')
                    ->badge()
                    ->color('warning'),
            ])
            ->filters([
                SelectFilter::make('user_id')->label(__('security.journal.user'))->relationship('user', 'name'),
                SelectFilter::make('result')->label(__('security.journal.result'))->options(self::options(StaffSignInResult::cases())),
                SelectFilter::make('channel')->label(__('security.journal.channel'))->options(self::options(StaffSignInChannel::cases())),
                TernaryFilter::make('new_device')->label(__('security.journal.new_only')),
                Filter::make('period')
                    ->schema([
                        DatePicker::make('from')->label(__('security.journal.period_from')),
                        DatePicker::make('until')->label(__('security.journal.period_to')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $date) => $q->where('created_at', '>=', $date.' 00:00:00'))
                        ->when($data['until'] ?? null, fn (Builder $q, string $date) => $q->where('created_at', '<=', $date.' 23:59:59'))),
                Filter::make('ip')
                    ->schema([TextInput::make('ip')->label(__('security.journal.ip'))])
                    ->query(fn (Builder $query, array $data): Builder => $query->when($data['ip'] ?? null, fn (Builder $q, string $ip) => $q->where('ip', $ip))),
            ])
            ->recordActions([
                Action::make('unlock')
                    ->label(__('security.journal.unlock'))
                    ->icon(Heroicon::OutlinedLockOpen)
                    ->requiresConfirmation()
                    ->visible(fn (StaffSignIn $record): bool => $record->result === StaffSignInResult::Locked
                        && $record->user !== null
                        && app(PermissionService::class)->allowsCurrent('staff_sign_ins.manage')
                        && app(StaffLoginLockout::class)->isLocked($record->user))
                    ->action(function (StaffSignIn $record): void {
                        $actor = auth()->user();
                        abort_unless($actor instanceof User && $record->user !== null, 403);
                        app(StaffLoginLockout::class)->unlock($actor, $record->user);
                        Notification::make()->success()->title(__('security.journal.unlocked'))->send();
                    }),
            ])
            ->defaultSort('id', 'desc')
            ->defaultPaginationPageOption(50);
    }

    /**
     * @param  array<int, StaffSignInResult|StaffSignInChannel>  $cases
     * @return array<string, string>
     */
    private static function options(array $cases): array
    {
        $options = [];

        foreach ($cases as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    public static function getPages(): array
    {
        return ['index' => ListStaffSignIns::route('/')];
    }
}
