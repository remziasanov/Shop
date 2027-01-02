<?php

declare(strict_types=1);

namespace App\Filament\Resources\Webhooks\WebhookEndpoints;

use App\Enums\OrderType;
use App\Enums\WebhookEvent;
use App\Filament\Resources\Webhooks\WebhookEndpoints\Pages\CreateWebhookEndpoint;
use App\Filament\Resources\Webhooks\WebhookEndpoints\Pages\EditWebhookEndpoint;
use App\Filament\Resources\Webhooks\WebhookEndpoints\Pages\ListWebhookEndpoints;
use App\Filament\Support\EmptyState;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Integrations\Webhooks\SendResult;
use App\Services\Integrations\Webhooks\WebhookEndpoints;
use App\Services\Integrations\Webhooks\WebhookFeatures;
use App\Services\Integrations\Webhooks\WebhookOutbox;
use App\Services\Users\PermissionService;
use App\Settings\IntegrationSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * «Интеграции → Вебхуки» (WH-11): the addresses. Every change goes through {@see WebhookEndpoints}; the section
 * appears once webhooks were switched on (WH-01). The secret is shown once, after creating or rotating, and is never
 * part of the Livewire state.
 */
class WebhookEndpointResource extends Resource
{
    public const SECRET_FLASH = 'webhook_secret';

    protected static ?string $model = WebhookEndpoint::class;

    /** Russian labels are sentence case: «Журнал правил», not «Журнал Правил». */
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'webhooks';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    protected static ?int $navigationSort = 10;

    protected static bool $isGloballySearchable = false;

    public static function canViewAny(): bool
    {
        return app(WebhookFeatures::class)->seen() && app(PermissionService::class)->allowsCurrent('webhooks.view');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('integrations.navigation.group');
    }

    public static function getNavigationBadge(): ?string
    {
        return app(WebhookFeatures::class)->enabled() ? null : __('integrations.webhooks.off_badge');
    }

    public static function getNavigationLabel(): string
    {
        return __('integrations.webhooks.title');
    }

    public static function getModelLabel(): string
    {
        return __('integrations.webhooks.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('integrations.webhooks.title');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(__('integrations.webhooks.name'))->required()->maxLength(255),
            TextInput::make('url')
                ->label(__('integrations.webhooks.url'))
                ->helperText(__('integrations.hints.url'))
                ->maxLength(2048)
                ->autocomplete(false)
                ->required(fn (string $operation): bool => $operation === 'create'),
            CheckboxList::make('events')
                ->label(__('integrations.webhooks.events'))
                ->options(self::eventOptions(WebhookEndpoints::SELECTABLE_EVENTS))->helperText(__('integrations.hints.events'))
                ->required(),
            CheckboxList::make('request_types')
                ->label(__('integrations.webhooks.request_types'))
                ->options(OrderType::options())->helperText(__('integrations.hints.request_types'))
                ->default([OrderType::Order->value])
                ->required(),
            Toggle::make('is_active')->label(__('integrations.webhooks.is_active'))->default(true)->helperText(__('integrations.hints.is_active')),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return EmptyState::apply($table, 'webhook_endpoints', [CreateAction::make()])
            ->defaultSort('id')
            ->columns([
                TextColumn::make('name')->label(__('integrations.webhooks.name'))->searchable(),
                TextColumn::make('url_host')->label(__('integrations.webhooks.host'))->searchable(),
                TextColumn::make('events')
                    ->label(__('integrations.webhooks.events'))
                    ->state(fn (WebhookEndpoint $record): string => implode(', ', array_map(
                        fn (string $event): string => self::eventLabel($event),
                        $record->events,
                    )))
                    ->wrap(),
                TextColumn::make('state')
                    ->label(__('integrations.webhooks.state'))
                    ->state(fn (WebhookEndpoint $record): string => self::stateLabel($record))
                    ->description(fn (WebhookEndpoint $record): ?string => Cache::has(WebhookOutbox::overflowKey($record->id)) ? __('integrations.webhooks.states.overflow') : null)
                    ->badge()
                    ->color(fn (WebhookEndpoint $record): string => $record->disabled_at !== null ? 'danger' : (! $record->is_active || $record->paused_until?->gt(now()) ? 'warning' : 'success')),
                TextColumn::make('with_contacts')
                    ->label(__('integrations.webhooks.with_contacts'))
                    ->formatStateUsing(fn (bool $state): string => __($state ? 'integrations.webhooks.contacts_yes' : 'integrations.webhooks.contacts_no')),
                TextColumn::make('last_success_at')->label(__('integrations.webhooks.last_success'))->dateTime()->placeholder(__('integrations.webhooks.never')),
            ])
            ->recordActions([
                self::testAction(),
                self::enableAction(),
                EditAction::make(),
            ]);
    }

    public static function testAction(): Action
    {
        return Action::make('test')
            ->label(__('integrations.webhooks.actions.test'))
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->authorize(fn (WebhookEndpoint $record): bool => Gate::allows('update', $record))
            // WH-01: nothing is sent while webhooks are off.
            ->disabled(fn (): bool => ! app(WebhookFeatures::class)->enabled())
            ->action(function (WebhookEndpoint $record): void {
                self::notifyResult(self::guarded(fn () => app(WebhookEndpoints::class)->test(self::actor(), $record)));
            });
    }

    public static function enableAction(): Action
    {
        return Action::make('enable')
            ->label(__('integrations.webhooks.actions.enable'))
            ->icon(Heroicon::OutlinedPlay)
            ->visible(fn (WebhookEndpoint $record): bool => $record->disabled_at !== null)
            ->authorize(fn (WebhookEndpoint $record): bool => Gate::allows('update', $record))
            // WH-01: nothing is sent while webhooks are off.
            ->disabled(fn (): bool => ! app(WebhookFeatures::class)->enabled())
            ->action(function (WebhookEndpoint $record): void {
                self::notifyResult(self::guarded(fn () => app(WebhookEndpoints::class)->enable(self::actor(), $record)));
                $record->refresh();
            });
    }

    public static function contactsAction(): Action
    {
        return Action::make('contacts')
            ->label(fn (WebhookEndpoint $record): string => __($record->with_contacts ? 'integrations.webhooks.actions.disable_contacts' : 'integrations.webhooks.actions.enable_contacts'))
            ->icon(Heroicon::OutlinedIdentification)
            ->authorize(fn (WebhookEndpoint $record): bool => Gate::allows('update', $record))
            // NF-178: contacts can only be switched on once the policy flag is set.
            ->disabled(fn (WebhookEndpoint $record): bool => ! $record->with_contacts && ! app(IntegrationSettings::class)->integrations_policy_ack)
            ->requiresConfirmation()
            ->modalDescription(fn (WebhookEndpoint $record): ?string => $record->with_contacts ? null : __('integrations.webhooks.actions.enable_contacts_confirm'))
            ->action(function (WebhookEndpoint $record): void {
                self::guarded(fn () => app(WebhookEndpoints::class)->setContacts(self::actor(), $record, ! $record->with_contacts));
            });
    }

    public static function flashSecret(WebhookEndpoint $endpoint, string $secret): void
    {
        // Encrypted: the session is a file on the server.
        session()->flash(self::SECRET_FLASH, ['id' => $endpoint->id, 'secret' => Crypt::encryptString($secret)]);
    }

    /**
     * @param  list<WebhookEvent>  $events
     * @return array<string, string>
     */
    public static function eventOptions(array $events): array
    {
        $options = [];

        foreach ($events as $event) {
            $options[$event->value] = self::eventLabel($event->value);
        }

        return $options;
    }

    public static function eventLabel(string $event): string
    {
        return __('integrations.webhooks.event_names.'.str_replace('.', '_', $event));
    }

    public static function stateLabel(WebhookEndpoint $record): string
    {
        return match (true) {
            $record->disabled_at !== null => __('integrations.webhooks.states.disabled', ['reason' => $record->disabled_reason === null ? '' : __('integrations.webhooks.disable_reasons.'.$record->disabled_reason->value)]),
            ! $record->is_active => __('integrations.webhooks.states.off'),
            $record->paused_until !== null && $record->paused_until->gt(now()) => __('integrations.webhooks.states.paused', ['time' => $record->paused_until->format('H:i')]),
            default => __('integrations.webhooks.states.working'),
        };
    }

    /**
     * A refusal of the service becomes a notification.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T|null
     */
    public static function guarded(callable $work): mixed
    {
        try {
            return $work();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

            return null;
        }
    }

    private static function notifyResult(?SendResult $result): void
    {
        if ($result === null) {
            return;
        }

        $params = ['status' => $result->status ?? '—', 'ms' => $result->durationMs];

        if ($result->successful()) {
            Notification::make()->success()->title(__('integrations.webhooks.notifications.test_ok', $params))->send();

            return;
        }

        Notification::make()->danger()
            ->title(__('integrations.webhooks.notifications.test_failed', $params + ['error' => __('integrations.webhooks.failures.'.$result->failure->value)]))
            ->send();
    }

    private static function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWebhookEndpoints::route('/'),
            'create' => CreateWebhookEndpoint::route('/create'),
            'edit' => EditWebhookEndpoint::route('/{record}/edit'),
        ];
    }
}
