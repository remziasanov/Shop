<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Enums\FeedAdultMode;
use App\Enums\FeedBuildTrigger;
use App\Enums\FeedCategoryMode;
use App\Enums\MetrikaPriceMode;
use App\Filament\Concerns\AdminOnlySettingsPage;
use App\Filament\Pages\Settings\Sections\Marketing\FeedTab;
use App\Filament\Pages\Settings\Sections\Marketing\IndexNowTab;
use App\Filament\Pages\Settings\Sections\Marketing\MetrikaTab;
use App\Filament\Pages\Settings\Sections\Marketing\SearchTab;
use App\Filament\Pages\Settings\Sections\Marketing\SourceTab;
use App\Services\Feeds\YmlFeedBuilder;
use App\Services\Seo\IndexNowKey;
use App\Settings\MarketingSettings;
use BackedEnum;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Settings → «Продвижение» (NF-73). Every tab is a class of its own in Sections/Marketing. A tab stays hidden until its
 * feature exists (`isLive()`; stored values are kept: hidden fields are not saved), and the page is not in the menu while
 * no tab is live.
 */
class ManageMarketingSettings extends SettingsPage
{
    use AdminOnlySettingsPage;

    /** The tabs in display order. */
    public const TABS = [FeedTab::class, IndexNowTab::class, SearchTab::class, MetrikaTab::class, SourceTab::class];

    protected static string $settings = MarketingSettings::class;

    protected static string $translationKey = 'marketing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?int $navigationSort = 65;

    public static function getNavigationLabel(): string
    {
        return __('marketing.title');
    }

    public function getTitle(): string
    {
        return __('marketing.title');
    }

    public static function shouldRegisterNavigation(): bool
    {
        foreach (self::TABS as $tab) {
            if ($tab::isLive()) {
                return parent::shouldRegisterNavigation();
            }
        }

        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('marketing')->persistTabInQueryString()->tabs(array_map(fn (string $tab): Tab => $tab::make(), self::TABS)),
        ])->columns(1);
    }

    /**
     * Empty text fields are stored as null. Only the fields of visible tabs are in the data.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        foreach (['feed_sales_notes', 'feed_company_name', 'llms_intro', 'metrika_counter_id'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = filled($data[$key]) ? trim((string) $data[$key]) : null;
            }
        }

        if (array_key_exists('feed_category_ids', $data)) {
            $data['feed_category_ids'] = array_values(array_map(intval(...), (array) $data['feed_category_ids']));
        }

        // The select fields give strings, the settings properties are enums and an integer.
        foreach (['feed_category_mode' => FeedCategoryMode::class, 'feed_adult_mode' => FeedAdultMode::class, 'metrika_price_mode' => MetrikaPriceMode::class] as $key => $enum) {
            if (is_string($data[$key] ?? null)) {
                $data[$key] = $enum::from($data[$key]);
            }
        }

        if (array_key_exists('feed_interval_hours', $data)) {
            $data['feed_interval_hours'] = (int) $data['feed_interval_hours'];
        }

        return $data;
    }

    /** The stored feed settings as they were before the save in progress. */
    private string $feedBefore = '';

    protected function beforeSave(): void
    {
        $this->feedBefore = $this->feedState();
    }

    /**
     * FD-02, FD-10, FD-15: the first enabling of IndexNow creates the key; a changed feed setting queues a rebuild (saving
     * another tab does not), switching the feed off removes the published file.
     */
    protected function afterSave(): void
    {
        $settings = app(MarketingSettings::class);

        if ($settings->indexnow_enabled) {
            $this->data['indexnow_key'] = app(IndexNowKey::class)->ensure();
        }

        $feed = app(YmlFeedBuilder::class);

        if (! $settings->feed_enabled) {
            $feed->disable();
        } elseif ($this->feedState() !== $this->feedBefore) {
            $feed->request(FeedBuildTrigger::Settings);
        }
    }

    /**
     * Every `feed_*` setting in a comparable form (the order of the chosen categories does not matter).
     */
    private function feedState(): string
    {
        $values = array_filter(
            app(MarketingSettings::class)->toArray(),
            fn (string $name): bool => str_starts_with($name, 'feed_'),
            ARRAY_FILTER_USE_KEY,
        );
        sort($values['feed_category_ids']);

        return json_encode($values, JSON_THROW_ON_ERROR);
    }
}
