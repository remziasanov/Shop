<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users;

use App\Enums\SystemRole;
use App\Exceptions\StaffAccessException;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Support\EmptyState;
use App\Filament\Support\UserSecurityActions;
use App\Models\Role;
use App\Models\User;
use App\Services\Telegram\TelegramLinkService;
use App\Services\Users\AdminGuard;
use App\Services\Users\EscalationGuard;
use App\Services\Users\StaffAccountService;
use App\Services\Users\StaffTwoFactor;
use App\Settings\SecuritySettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rules\Password;
use UnitEnum;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?int $navigationSort = 90;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.settings');
    }

    public static function getModelLabel(): string
    {
        return __('shop.users.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('shop.users.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label(__('shop.users.fields.name'))
                ->required()
                ->maxLength(255),
            TextInput::make('email')
                ->label(__('shop.users.fields.email'))
                ->email()
                ->required()
                ->maxLength(255)
                ->unique(ignoreRecord: true),
            Select::make('role_id')
                ->label(__('shop.users.fields.role'))
                ->options(fn (?User $record): array => static::roleOptions($record))
                ->default(fn (): ?int => static::defaultRoleId())
                ->required()
                ->native(false)
                ->disabled(fn (?User $record): bool => static::isLocked($record))
                ->dehydrated(fn (?User $record): bool => ! static::isLocked($record))
                ->helperText(fn (?User $record): ?string => static::isLocked($record) ? __('shop.users.locked_hint') : null),
            Toggle::make('is_active')
                ->label(__('shop.users.fields.is_active'))
                ->default(true)
                ->disabled(fn (?User $record): bool => static::isLocked($record))
                ->dehydrated(fn (?User $record): bool => ! static::isLocked($record)),
            TextInput::make('password')
                ->label(__('shop.users.fields.password'))
                ->password()
                ->revealable()
                ->required(fn (string $operation): bool => $operation === 'create')
                ->rule(Password::min(10))
                ->confirmed()
                ->dehydrated(fn (?string $state): bool => filled($state))
                ->helperText(fn (string $operation): string => $operation === 'edit'
                    ? __('shop.users.password_hint_edit')
                    : __('shop.users.password_hint')),
            TextInput::make('password_confirmation')
                ->label(__('shop.users.fields.password_confirmation'))
                ->password()
                ->revealable()
                ->required(fn (string $operation): bool => $operation === 'create')
                ->dehydrated(false),
            // TF-16: the state of the second step on the card, while it is on.
            Text::make(fn (?User $record): string => $record === null ? '' : __('security.users.column').': '.static::twoFactorState($record))
                ->visible(fn (?User $record): bool => $record !== null && $record->exists && app(SecuritySettings::class)->two_factor_enabled),
        ])->columns(2);
    }

    /**
     * Roles the signed-in staff member may assign (RB-08), plus the role the record already has.
     *
     * @return array<int, string>
     */
    public static function roleOptions(?User $record): array
    {
        $actor = auth()->user();
        $roles = $actor instanceof User ? app(EscalationGuard::class)->assignableRoles($actor) : new Collection;
        $options = $roles->pluck('name', 'id')->all();

        if ($record !== null && $record->role_id !== null && ! isset($options[$record->role_id])) {
            $options[$record->role_id] = (string) Role::query()->whereKey($record->role_id)->value('name');
        }

        return $options;
    }

    protected static function defaultRoleId(): ?int
    {
        $id = Role::query()->where('code', SystemRole::Manager->value)->value('id');

        return $id !== null ? (int) $id : null;
    }

    public static function isLocked(?User $record): bool
    {
        $actor = auth()->user();

        return $record !== null && $record->exists
            && app(AdminGuard::class)->isLocked($record, $actor instanceof User ? $actor : null);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'users', [CreateAction::make()])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['role:id,name', 'telegramAccount:id,user_id,username,first_name']))
            ->columns([
                TextColumn::make('name')
                    ->label(__('shop.users.fields.name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label(__('shop.users.fields.email'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('role.name')
                    ->label(__('shop.users.fields.role'))
                    ->badge()
                    ->placeholder('—'),
                // TS-02: the Telegram linked to the staff member.
                TextColumn::make('telegramAccount.username')
                    ->label(__('telegram_staff.users.column'))
                    ->state(fn (User $record): string => $record->telegramAccount === null
                        ? __('telegram_staff.users.not_linked')
                        : (filled($record->telegramAccount->username) ? '@'.$record->telegramAccount->username : (string) $record->telegramAccount->first_name))
                    ->color(fn (User $record): string => $record->telegramAccount === null ? 'gray' : 'success'),
                IconColumn::make('is_active')
                    ->label(__('shop.users.fields.is_active'))
                    ->boolean(),
                // TF-16: only while the second step is on.
                TextColumn::make('two_factor_state')
                    ->label(__('security.users.column'))
                    ->state(fn (User $record): string => static::twoFactorState($record))
                    ->visible(fn (): bool => app(SecuritySettings::class)->two_factor_enabled),
                TextColumn::make('created_at')
                    ->label(__('shop.users.fields.created_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('two_factor_configured')
                    ->label(__('security.users.column'))
                    ->trueLabel(__('security.users.configured'))
                    ->falseLabel(__('security.users.not_configured'))
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('app_authentication_secret'),
                        false: fn (Builder $query): Builder => $query->whereNull('app_authentication_secret'),
                        blank: fn (Builder $query): Builder => $query,
                    )
                    ->visible(fn (): bool => app(SecuritySettings::class)->two_factor_enabled),
            ])
            ->recordActions([
                EditAction::make(),
                // TS-02: an administrator removes the link; the buttons and the «Рабочее место» stop at once.
                Action::make('unlink_telegram')
                    ->label(__('telegram_staff.users.unlink'))
                    ->icon(Heroicon::OutlinedLinkSlash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('telegram_staff.users.unlink_confirm'))
                    ->visible(fn (User $record): bool => $record->telegramAccount !== null && Gate::allows('update', $record))
                    ->action(function (User $record): void {
                        abort_unless(Gate::allows('update', $record), 403);
                        $actor = auth()->user();
                        app(TelegramLinkService::class)->unlinkStaff($record, $actor instanceof User ? $actor : null);
                        Notification::make()->success()->title(__('telegram_staff.users.unlinked'))->send();
                    }),
                ...UserSecurityActions::make(),
                DeleteAction::make()->modalDescription(__('help_actions.users.delete'))->using(fn (User $record) => static::deleteRecord($record)),
            ])
            ->defaultSort('name');
    }

    /**
     * «Настроен», «Не настроен», «Срок до 19.01», «Нужна настройка».
     */
    public static function twoFactorState(User $record): string
    {
        $twoFactor = app(StaffTwoFactor::class);

        if ($twoFactor->isConfigured($record)) {
            return __('security.users.configured');
        }

        if ($twoFactor->isUnreadable($record) || $record->two_factor_was_protected) {
            return __('security.users.needs_setup');
        }

        if (! $twoFactor->isRequiredFor($record)) {
            return __('security.users.not_configured');
        }

        $started = $record->two_factor_grace_started_at;

        if ($started === null) {
            return __('security.users.not_configured');
        }

        return $twoFactor->graceDaysLeft($record) === 0
            ? __('security.users.needs_setup')
            : __('security.users.grace_until', ['date' => $started->copy()->addDays(app(SecuritySettings::class)->two_factor_grace_days)->format('d.m')]);
    }

    /**
     * Deletion through the service: rights, escalation, last administrator and the audit entry (RB-07, RB-12).
     */
    public static function deleteRecord(User $record): bool
    {
        $actor = auth()->user();

        try {
            app(StaffAccountService::class)->delete($record, $actor instanceof User ? $actor : abort(403));
        } catch (StaffAccessException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return false;
        }

        return true;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}
