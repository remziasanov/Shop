<?php

declare(strict_types=1);

namespace App\Filament\Resources\Webhooks\WebhookDeliveries;

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Filament\Resources\Webhooks\WebhookDeliveries\Pages\ListWebhookDeliveries;
use App\Filament\Resources\Webhooks\WebhookEndpoints\WebhookEndpointResource;
use App\Filament\Support\EmptyState;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\Integrations\Webhooks\WebhookEndpoints;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * WH-11: the message journal. Read only, except «Отправить повторно»; the body is seen with `webhooks.manage`.
 */
class WebhookDeliveryResource extends Resource
{
    protected static ?string $model = WebhookDelivery::class;

    /** Russian labels are sentence case: «Журнал правил», not «Журнал Правил». */
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'webhook-journal';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 11;

    protected static bool $isGloballySearchable = false;

    public static function canViewAny(): bool
    {
        return WebhookEndpointResource::canViewAny();
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('integrations.navigation.group');
    }

    public static function getNavigationLabel(): string
    {
        return __('integrations.webhooks.journal');
    }

    public static function getModelLabel(): string
    {
        return __('integrations.webhooks.message');
    }

    public static function getPluralModelLabel(): string
    {
        return __('integrations.webhooks.journal');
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
        return EmptyState::apply($table, 'webhook_deliveries')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['order:id,number', 'endpoint:id,name']))
            ->defaultSort('id', 'desc')
            ->defaultPaginationPageOption(50)
            ->columns([
                TextColumn::make('created_at')->label(__('integrations.webhooks.columns.created_at'))->dateTime()->sortable(),
                TextColumn::make('endpoint.name')->label(__('integrations.webhooks.columns.endpoint')),
                TextColumn::make('event')
                    ->label(__('integrations.webhooks.columns.event'))
                    ->formatStateUsing(fn (WebhookDelivery $record): string => WebhookEndpointResource::eventLabel($record->event->value)),
                TextColumn::make('order.number')->label(__('integrations.webhooks.columns.order'))->placeholder('—'),
                TextColumn::make('status')
                    ->label(__('integrations.webhooks.columns.status'))
                    ->formatStateUsing(fn (WebhookDelivery $record): string => __('integrations.webhooks.statuses.'.$record->status->value))
                    ->badge()
                    ->color(fn (WebhookDelivery $record): string => match ($record->status) {
                        WebhookDeliveryStatus::Sent => 'success',
                        WebhookDeliveryStatus::Pending => 'warning',
                        WebhookDeliveryStatus::Cancelled => 'gray',
                        default => 'danger',
                    }),
                TextColumn::make('attempts')->label(__('integrations.webhooks.columns.attempts')),
                TextColumn::make('last_http_status')->label(__('integrations.webhooks.columns.http_status'))->placeholder('—'),
                TextColumn::make('last_error')
                    ->label(__('integrations.webhooks.columns.error'))
                    ->formatStateUsing(fn (WebhookDelivery $record): string => $record->last_error === null ? '' : __('integrations.webhooks.failures.'.$record->last_error->value))
                    ->placeholder('—'),
                TextColumn::make('duration_ms')->label(__('integrations.webhooks.columns.duration'))->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('webhook_endpoint_id')->label(__('integrations.webhooks.columns.endpoint'))->relationship('endpoint', 'name'),
                SelectFilter::make('event')->label(__('integrations.webhooks.columns.event'))->options(WebhookEndpointResource::eventOptions(WebhookEvent::cases())),
                SelectFilter::make('status')->label(__('integrations.webhooks.columns.status'))->options(collect(WebhookDeliveryStatus::cases())
                    ->mapWithKeys(fn (WebhookDeliveryStatus $status): array => [$status->value => __('integrations.webhooks.statuses.'.$status->value)])->all()),
                Filter::make('period')
                    ->schema([
                        DatePicker::make('from')->label(__('integrations.webhooks.columns.from')),
                        DatePicker::make('until')->label(__('integrations.webhooks.columns.until')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $date) => $q->where('created_at', '>=', $date.' 00:00:00'))
                        ->when($data['until'] ?? null, fn (Builder $q, string $date) => $q->where('created_at', '<=', $date.' 23:59:59'))),
            ])
            ->recordActions([
                Action::make('payload')
                    ->label(__('integrations.webhooks.actions.payload'))
                    ->icon(Heroicon::OutlinedCodeBracket)
                    ->authorize(fn (WebhookDelivery $record): bool => Gate::allows('viewPayload', $record))
                    ->modalSubmitAction(false)
                    ->modalContent(fn (WebhookDelivery $record): HtmlString => self::body($record)),
                Action::make('resend')
                    ->label(__('integrations.webhooks.actions.resend'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->authorize(fn (WebhookDelivery $record): bool => Gate::allows('resend', $record))
                    ->requiresConfirmation()
                    ->action(function (WebhookDelivery $record): void {
                        $actor = auth()->user();
                        abort_unless($actor instanceof User, 403);

                        if (WebhookEndpointResource::guarded(fn () => app(WebhookEndpoints::class)->resend($actor, $record)) !== null) {
                            Notification::make()->success()->title(__('integrations.webhooks.notifications.resent'))->send();
                        }
                    }),
            ]);
    }

    private static function body(WebhookDelivery $record): HtmlString
    {
        if ($record->payload === null) {
            return new HtmlString(e(__('integrations.webhooks.body_erased')));
        }

        $pretty = json_encode(json_decode($record->payload, true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new HtmlString('<pre style="white-space:pre-wrap;word-break:break-word">'.e((string) $pretty).'</pre>');
    }

    public static function getPages(): array
    {
        return ['index' => ListWebhookDeliveries::route('/')];
    }
}
