<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Marketing;

use App\Enums\AuditAction;
use App\Filament\Pages\Settings\ManageMarketingSettings;
use App\Filament\Support\FeatureStatus;
use App\Services\Seo\IndexNowClient;
use App\Services\Seo\IndexNowKey;
use App\Services\Seo\IndexNowQueue;
use App\Services\Users\AuditLogger;
use App\Settings\MarketingSettings;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Illuminate\Support\Facades\RateLimiter;

/**
 * «IndexNow» (FD-15) with the state of the queue and the actions (FD-21). The key is created by the service.
 */
final class IndexNowTab
{
    /** Whether the feature exists: until then the tab is hidden. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('indexnow')
            ->label(__('marketing.tabs.indexnow'))
            ->hidden(! self::isLive())
            ->schema([
                View::make('filament.settings.indexnow-state')->viewData(fn (): array => self::state()),
                Actions::make([
                    Action::make('checkIndexNow')
                        ->label(__('indexnow.state.check'))
                        ->color('gray')
                        ->visible(fn (ManageMarketingSettings $livewire): bool => $livewire->canEdit())
                        ->action(fn (ManageMarketingSettings $livewire) => self::check($livewire)),
                    Action::make('newIndexNowKey')
                        ->label(__('indexnow.state.new_key'))
                        ->color('gray')
                        ->visible(fn (ManageMarketingSettings $livewire): bool => $livewire->canEdit())
                        ->requiresConfirmation()
                        ->modalDescription(__('indexnow.state.new_key_confirm'))
                        ->action(fn (ManageMarketingSettings $livewire) => self::newKey($livewire)),
                ])->key('indexnowActions'),
                FeatureStatus::make('indexnow'),
                Toggle::make('indexnow_enabled')->label(__('indexnow.fields.indexnow_enabled'))->helperText(__('indexnow.hints.indexnow_enabled')),
                // Read only and never saved from the form: the key is created by the service.
                TextInput::make('indexnow_key')
                    ->label(__('indexnow.fields.indexnow_key'))
                    ->helperText(__('indexnow.hints.indexnow_key'))
                    ->readOnly()
                    ->dehydrated(false),
            ]);
    }

    /**
     * @return array{queued: int, today: int, lastAt: ?string, code: ?int, pausedUntil: ?string}
     */
    private static function state(): array
    {
        $client = app(IndexNowClient::class);
        $settings = app(MarketingSettings::class);
        $time = fn (mixed $moment): ?string => blank($moment) ? null : CarbonImmutable::parse($moment)->timezone((string) config('app.timezone'))->format('d.m.Y H:i');

        return [
            'queued' => app(IndexNowQueue::class)->pending(),
            'today' => $client->sentToday(),
            'lastAt' => $time($settings->indexnow_last_response_at),
            'code' => $settings->indexnow_last_response_code,
            'pausedUntil' => $time($client->pausedUntil()),
        ];
    }

    private static function check(ManageMarketingSettings $livewire): void
    {
        abort_unless($livewire->canEdit(), 403);

        // FD-21: not more than once a minute.
        if (! RateLimiter::attempt('indexnow:check', 1, fn (): bool => true, 60)) {
            Notification::make()->warning()->title(__('indexnow.state.check_result.too_often'))->send();

            return;
        }

        app(AuditLogger::class)->record(AuditAction::MarketingIndexNowCheck);
        $result = app(IndexNowClient::class)->check();
        $notification = Notification::make()->title(__('indexnow.state.check_result.'.$result['state'], ['code' => $result['code'] ?? __('indexnow.state.no_answer')]));
        ($result['state'] === 'sent' ? $notification->success() : $notification->danger())->send();
    }

    private static function newKey(ManageMarketingSettings $livewire): void
    {
        abort_unless($livewire->canEdit(), 403);
        app(AuditLogger::class)->record(AuditAction::MarketingIndexNowKey);
        $livewire->data['indexnow_key'] = app(IndexNowKey::class)->regenerate();
        Notification::make()->success()->title(__('indexnow.state.key_created'))->send();
    }
}
