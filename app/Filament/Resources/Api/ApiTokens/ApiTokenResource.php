<?php

declare(strict_types=1);

namespace App\Filament\Resources\Api\ApiTokens;

use App\Enums\ApiAbility;
use App\Filament\Resources\Api\ApiTokens\Pages\ApiConnectGuide;
use App\Filament\Resources\Api\ApiTokens\Pages\CreateApiToken;
use App\Filament\Resources\Api\ApiTokens\Pages\EditApiToken;
use App\Filament\Resources\Api\ApiTokens\Pages\ListApiTokens;
use App\Filament\Support\EmptyState;
use App\Models\ApiToken;
use App\Models\User;
use App\Services\Integrations\Api\ApiFeatures;
use App\Services\Integrations\Api\ApiTokenExpiry;
use App\Services\Integrations\Api\ApiTokens;
use App\Services\Integrations\IntegrationSettingsWriter;
use App\Services\Users\PermissionService;
use App\Settings\IntegrationSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * «Интеграции → API» (API-13): the tokens. Every change goes through {@see ApiTokens}; the section appears once the API
 * was switched on (WH-01, NF-173). The value of a token is shown once, after creating it, and is never part of the
 * Livewire state.
 */
class ApiTokenResource extends Resource
{
    public const TOKEN_FLASH = 'api_token_value';

    protected static ?string $model = ApiToken::class;

    /** Russian labels are sentence case: «Журнал правил», not «Журнал Правил». */
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'api-tokens';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?int $navigationSort = 20;

    protected static bool $isGloballySearchable = false;

    public static function canViewAny(): bool
    {
        return app(ApiFeatures::class)->seen() && app(PermissionService::class)->allowsCurrent('api_tokens.view');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('integrations.navigation.group');
    }

    public static function getNavigationBadge(): ?string
    {
        return app(ApiFeatures::class)->enabled() ? null : __('integrations.api.off_badge');
    }

    public static function getNavigationLabel(): string
    {
        return __('integrations.api.title');
    }

    public static function getModelLabel(): string
    {
        return __('integrations.api.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('integrations.api.title');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(__('integrations.api.name'))->required()->maxLength(ApiTokens::MAX_NAME),
            CheckboxList::make('abilities')
                ->label(__('integrations.api.abilities_label'))
                ->helperText(__('integrations.hints.abilities'))
                ->options(fn (?ApiToken $record): array => self::abilityOptions($record))
                ->disableOptionWhen(fn (string $value, ?ApiToken $record): bool => self::contactsLocked($value, $record))
                ->descriptions(fn (?ApiToken $record): array => self::contactsLocked(ApiAbility::OrdersContacts->value, $record)
                    ? [ApiAbility::OrdersContacts->value => __('api.errors.token_contacts_policy')]
                    : [])
                ->required(),
            Select::make('days')
                ->label(__('integrations.api.term'))->helperText(__('integrations.hints.days'))
                ->options(collect(IntegrationSettingsWriter::API_TOKEN_DAYS)
                    ->mapWithKeys(fn (int $days): array => [$days => __('integrations.options.api_token_days.'.$days)])->all())
                ->default(fn (): int => app(IntegrationSettings::class)->api_token_days)
                ->selectablePlaceholder(false)
                ->required()
                ->visibleOn('create'),
            TagsInput::make('allowed_ips')
                ->label(__('integrations.api.allowed_ips'))
                ->helperText(__('integrations.hints.allowed_ips', ['limit' => ApiTokens::MAX_IPS]))
                ->splitKeys(['Tab', ',', ' ']),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'api_tokens', [CreateAction::make()])
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->label(__('integrations.api.name'))->searchable(),
                TextColumn::make('token_prefix')
                    ->label(__('integrations.api.prefix'))
                    ->formatStateUsing(fn (string $state): string => $state.'…'),
                TextColumn::make('abilities')
                    ->label(__('integrations.api.abilities_label'))
                    ->state(fn (ApiToken $record): string => implode(', ', array_map(self::abilityLabel(...), $record->abilities)))
                    ->wrap(),
                TextColumn::make('expires_at')->label(__('integrations.api.expires_at'))->dateTime()->placeholder(__('integrations.api.no_expiry')),
                TextColumn::make('last_used_at')->label(__('integrations.api.last_used_at'))->dateTime()->placeholder(__('integrations.api.never')),
                TextColumn::make('state')
                    ->label(__('integrations.api.state'))
                    ->state(fn (ApiToken $record): string => __('integrations.api.states.'.self::stateOf($record)))
                    ->badge()
                    ->color(fn (ApiToken $record): string => match (self::stateOf($record)) {
                        'active' => 'success',
                        'soon' => 'warning',
                        'expired' => 'danger',
                        default => 'gray',
                    }),
            ])
            ->recordActions([
                EditAction::make(),
                self::revokeAction(),
            ]);
    }

    public static function revokeAction(): Action
    {
        return Action::make('revoke')
            ->label(__('integrations.api.actions.revoke'))
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->visible(fn (ApiToken $record): bool => $record->revoked_at === null)
            ->authorize(fn (ApiToken $record): bool => Gate::allows('revoke', $record))
            ->requiresConfirmation()
            ->modalDescription(__('integrations.api.actions.revoke_confirm'))
            ->action(function (ApiToken $record): void {
                app(ApiTokens::class)->revoke(self::actor(), $record);
                Notification::make()->success()->title(__('integrations.api.notifications.revoked'))->send();
            });
    }

    /** active, soon (ends within the notice period), expired or revoked. */
    public static function stateOf(ApiToken $token): string
    {
        return match (true) {
            $token->revoked_at !== null => 'revoked',
            $token->expires_at !== null && $token->expires_at->lessThanOrEqualTo(now()) => 'expired',
            $token->expires_at !== null && $token->expires_at->lessThanOrEqualTo(now()->addDays(ApiTokenExpiry::DAYS_BEFORE)) => 'soon',
            default => 'active',
        };
    }

    /**
     * The abilities the staff member may give; on an existing token also those it already has, so that keeping one
     * without the right is refused by the service with its message instead of being dropped silently.
     *
     * @return array<string, string>
     */
    public static function abilityOptions(?ApiToken $token): array
    {
        $grantable = array_map(fn (ApiAbility $ability): string => $ability->value, app(ApiTokens::class)->grantableAbilities(self::actor()));
        $options = [];

        foreach (ApiAbility::cases() as $ability) {
            if (in_array($ability->value, $grantable, true) || in_array($ability->value, $token === null ? [] : $token->abilities, true)) {
                $options[$ability->value] = self::abilityLabel($ability->value);
            }
        }

        return $options;
    }

    /** NF-178: contacts cannot be newly granted while the policy flag is off (the service refuses it too). */
    public static function contactsLocked(string $ability, ?ApiToken $token): bool
    {
        return $ability === ApiAbility::OrdersContacts->value
            && ! app(IntegrationSettings::class)->integrations_policy_ack
            && ! in_array($ability, $token === null ? [] : $token->abilities, true);
    }

    public static function abilityLabel(string $ability): string
    {
        return __('integrations.api.abilities.'.str_replace('.', '_', $ability));
    }

    /** Encrypted: the session is a file on the server. */
    public static function flashToken(ApiToken $token, string $value): void
    {
        session()->flash(self::TOKEN_FLASH, ['id' => $token->id, 'value' => Crypt::encryptString($value)]);
    }

    /**
     * A refusal of the service becomes a notification and stops the form.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function guarded(callable $work): mixed
    {
        try {
            return $work();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
        } catch (AuthorizationException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }

        throw new Halt;
    }

    public static function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListApiTokens::route('/'),
            'create' => CreateApiToken::route('/create'),
            'guide' => ApiConnectGuide::route('/guide'),
            'edit' => EditApiToken::route('/{record}/edit'),
        ];
    }
}
