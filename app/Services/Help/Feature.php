<?php

declare(strict_types=1);

namespace App\Services\Help;

use App\Enums\FeatureArea;
use Filament\Pages\Page;
use Illuminate\Support\Str;
use LogicException;
use Spatie\LaravelSettings\Settings;

/**
 * One function that a switch in the settings turns on (HN-05). Reads only settings, never the database (NF-184).
 */
final class Feature
{
    /**
     * @param  class-string<Settings>  $settings
     * @param  class-string<Page>  $page  the settings page with the switch
     * @param  list<FeatureDependency>  $dependencies
     * @param  string|null  $tab  translation key of the tab label, null when the page has no tabs
     * @param  bool  $tabInUrl  the page keeps the active tab in the query string, so the link can open it
     */
    public function __construct(
        public readonly string $key,
        public readonly string $settings,
        public readonly string $property,
        public readonly FeatureArea $area,
        public readonly string $page,
        public readonly array $dependencies = [],
        public readonly ?string $tab = null,
        private readonly bool $tabInUrl = false,
    ) {}

    public function title(): string
    {
        return __('help_features.features.'.$this->key.'.title');
    }

    public function description(): string
    {
        return __('help_features.features.'.$this->key.'.description');
    }

    /** The state of the switch; whether it acts also depends on {@see unmet()}. */
    public function isOn(): bool
    {
        return (bool) app($this->settings)->{$this->property};
    }

    /**
     * Conditions without which the switched on function does not act and that do not hold now.
     *
     * @return list<FeatureDependency>
     */
    public function unmet(): array
    {
        return array_values(array_filter($this->dependencies, fn (FeatureDependency $d): bool => $d->blocking && ! $d->met()));
    }

    /** `settings.<page>.update`: the right that makes the function visible (D-429). */
    public function permission(): string
    {
        $page = $this->page;

        if (! method_exists($page, 'settingsPermission')) {
            throw new LogicException($page.' is not a settings page with rights (AdminOnlySettingsPage).');
        }

        return $page::settingsPermission('update');
    }

    public function tabLabel(): ?string
    {
        return $this->tab === null ? null : __($this->tab);
    }

    public function url(): string
    {
        if (! $this->tabInUrl || $this->tab === null) {
            return $this->page::getUrl();
        }

        // The key Filament gives a tab of a form with the `data` state path (see Tabs\Tab::setUp()).
        return $this->page::getUrl(['tab' => Str::slug(Str::transliterate(__($this->tab), strict: true)).'::data::tab']);
    }

    /** «Настройки → Доставка, вкладка «Зоны и тарифы»». */
    public function location(): string
    {
        $text = __('help_features.location', ['page' => $this->page::getNavigationLabel()]);

        return $this->tab === null ? $text : __('help_features.location_tab', ['location' => $text, 'tab' => $this->tabLabel()]);
    }
}
