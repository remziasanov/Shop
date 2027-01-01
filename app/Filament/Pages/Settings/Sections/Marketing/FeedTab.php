<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings\Sections\Marketing;

use App\Enums\AuditAction;
use App\Enums\FeedAdultMode;
use App\Enums\FeedBuildTrigger;
use App\Enums\FeedCategoryMode;
use App\Filament\Pages\Settings\ManageMarketingSettings;
use App\Filament\Support\FeatureStatus;
use App\Models\FeedBuild;
use App\Services\Catalog\CategoryTree;
use App\Services\Feeds\FeedEligibility;
use App\Services\Feeds\YmlFeedBuilder;
use App\Services\Users\AuditLogger;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Livewire\Component;

/**
 * «Товарный фид» (FD-02) with the state of the last build and «Собрать сейчас» (FD-12).
 */
final class FeedTab
{
    /** Whether the feature exists: until then the tab is hidden. */
    public static function isLive(): bool
    {
        return true;
    }

    public static function make(): Tab
    {
        return Tab::make('feed')
            ->label(__('marketing.tabs.feed'))
            ->hidden(! self::isLive())
            ->schema([
                View::make('filament.settings.feed-state')
                    ->viewData(fn (): array => self::state())
                    ->columnSpanFull(),
                Actions::make([
                    Action::make('copyFeedUrl')
                        ->label(__('feed.state.copy'))
                        ->color('gray')
                        ->action(function (Component $livewire): void {
                            $livewire->js('window.navigator.clipboard.writeText('.json_encode(self::url(), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT).')');
                            Notification::make()->success()->title(__('feed.state.copied'))->send();
                        }),
                    Action::make('buildFeed')
                        ->label(__('feed.state.build'))
                        ->visible(fn (ManageMarketingSettings $livewire): bool => $livewire->canEdit())
                        ->disabled(fn (): bool => app(YmlFeedBuilder::class)->running() !== null)
                        ->action(fn (ManageMarketingSettings $livewire) => self::buildNow($livewire)),
                ])->key('feedActions')->columnSpanFull(),
                FeatureStatus::make('feed'),
                Toggle::make('feed_enabled')->label(__('feed.fields.feed_enabled'))->helperText(__('feed.hints.feed_enabled'))->columnSpanFull(),
                Select::make('feed_category_mode')
                    ->label(__('feed.fields.feed_category_mode'))
                    ->helperText(__('feed.hints.feed_category_mode'))
                    ->options(FeedCategoryMode::options())
                    ->required()->native(false)->live(),
                Select::make('feed_category_ids')
                    ->label(__('feed.fields.feed_category_ids'))
                    ->helperText(__('feed.hints.feed_category_ids'))
                    ->multiple()
                    ->options(fn (): array => app(CategoryTree::class)->options())
                    ->visible(fn (Get $get): bool => self::modeOf($get('feed_category_mode')) !== FeedCategoryMode::All),
                Toggle::make('feed_in_stock_only')->label(__('feed.fields.feed_in_stock_only')),
                Toggle::make('feed_with_photo_only')->label(__('feed.fields.feed_with_photo_only')),
                Select::make('feed_adult_mode')
                    ->label(__('feed.fields.feed_adult_mode'))
                    ->helperText(__('feed.hints.feed_adult_mode'))
                    ->options(FeedAdultMode::options())
                    ->required()->native(false),
                Select::make('feed_interval_hours')
                    ->label(__('feed.fields.feed_interval_hours'))
                    ->helperText(__('feed.hints.feed_interval_hours'))
                    ->options(collect([1, 3, 6, 12, 24])
                        ->mapWithKeys(fn (int $hours): array => [$hours => __('feed.interval', ['hours' => $hours])])
                        ->all())
                    ->required()->native(false),
                Toggle::make('feed_delivery')->label(__('feed.fields.feed_delivery')),
                Toggle::make('feed_pickup')->label(__('feed.fields.feed_pickup')),
                TextInput::make('feed_sales_notes')->label(__('feed.fields.feed_sales_notes'))->maxLength(50),
                TextInput::make('feed_company_name')
                    ->label(__('feed.fields.feed_company_name'))
                    ->helperText(__('feed.hints.feed_company_name'))
                    ->maxLength(100),
            ])
            ->columns(2);
    }

    public static function url(): string
    {
        return rtrim((string) config('app.url'), '/').route('feed.yml', [], false);
    }

    /**
     * @return array{url: string, warnings: list<string>, build: ?FeedBuild, skipped: string}
     */
    private static function state(): array
    {
        $build = FeedBuild::query()->latest('id')->first();
        $reason = app(FeedEligibility::class)->blockReason();
        $skipped = [];

        foreach ($build->skipped ?? [] as $code => $count) {
            $skipped[] = __('feed.skipped.'.$code).' — '.$count;
        }

        return [
            'url' => self::url(),
            'warnings' => $reason === null ? [] : [__('feed.state.guest_'.$reason)],
            'build' => $build,
            'skipped' => implode(', ', $skipped),
        ];
    }

    private static function buildNow(ManageMarketingSettings $livewire): void
    {
        abort_unless($livewire->canEdit(), 403);
        $builder = app(YmlFeedBuilder::class);

        if (! $builder->enabled()) {
            Notification::make()->warning()->title(__('feed.state.save_first'))->send();

            return;
        }

        app(AuditLogger::class)->record(AuditAction::MarketingFeedRebuild);
        $build = $builder->request(FeedBuildTrigger::Manual);
        Notification::make()->success()->title(__($build === null ? 'feed.state.build_deferred' : 'feed.state.build_queued'))->send();
    }

    private static function modeOf(mixed $state): FeedCategoryMode
    {
        return $state instanceof FeedCategoryMode ? $state : (FeedCategoryMode::tryFrom((string) $state) ?? FeedCategoryMode::All);
    }
}
