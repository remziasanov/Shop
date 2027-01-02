<?php

declare(strict_types=1);

use App\Enums\FeatureArea;
use App\Filament\Concerns\HasPageHelp;
use App\Filament\Pages\Settings\FeatureOverview;
use App\Filament\Pages\Settings\ManageGeneralSettings;
use App\Filament\Pages\Settings\ManageIntegrationSettings;
use App\Models\User;
use App\Services\Help\Feature;
use App\Services\Help\FeatureCatalog;
use App\Settings\HelpSettings;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/** @return list<class-string<Page>> every page of app/Filament/Pages/Settings */
function settingsPageClasses(): array
{
    $pages = [];

    foreach (glob(app_path('Filament/Pages/Settings/*.php')) as $file) {
        $class = 'App\\Filament\\Pages\\Settings\\'.basename($file, '.php');

        if (is_subclass_of($class, Page::class) && ! (new ReflectionClass($class))->isAbstract()) {
            $pages[] = $class;
        }
    }

    return $pages;
}

function pageHintsOn(bool $on): void
{
    $settings = app(HelpSettings::class);
    $settings->hints_enabled = $on;
    $settings->save();
}

beforeEach(function () {
    $this->actingAs(User::factory()->admin()->create());
});

it('has the «Как это работает» block on every settings page (HN-07, NF-187)', function () {
    $ids = [];

    foreach (settingsPageClasses() as $page) {
        expect(class_uses_recursive($page))->toContain(HasPageHelp::class);

        $id = $page::helpPageId();
        $ids[] = $id;

        expect(Lang::has('help_pages.'.$id.'.intro'))->toBeTrue($page);

        $lines = trans('help_pages.'.$id.'.intro');
        expect(count($lines))->toBeGreaterThan(0)->toBeLessThanOrEqual(4);

        foreach ($lines as $line) {
            expect(mb_strlen($line))->toBeLessThanOrEqual(110);
        }

        $this->get($page::getUrl())
            ->assertOk()
            ->assertSee('data-page-help="'.$id.'"', false)
            ->assertSee($lines[0]);
    }

    // No text without a page: the rest are the list pages (HN-12, ListHelpTest).
    $lists = array_map(
        fn (string $resource): string => $resource::getPages()['index']->getPage()::helpPageId(),
        Filament::getPanel('admin')->getResources(),
    );

    expect(array_keys(trans('help_pages')))->toEqualCanonicalizing([...$ids, ...array_values($lists), 'title']);
});

it('is a keyboard button that remembers the state in the browser (NF-186)', function () {
    $this->get(ManageGeneralSettings::getUrl())
        ->assertSee('<button', false)
        ->assertSee('aria-expanded="true"', false)
        ->assertSee('aria-controls="page-help-general"', false)
        ->assertSee('id="page-help-general"', false)
        ->assertSee('localStorage', false);
});

it('disappears while the hints are off (HN-01)', function () {
    pageHintsOn(false);

    foreach (settingsPageClasses() as $page) {
        $this->get($page::getUrl())->assertOk()->assertDontSee('data-page-help', false);
    }
});

it('adds no query to a settings page (NF-184)', function () {
    $count = function (string $url): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get($url)->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    foreach (settingsPageClasses() as $page) {
        $url = $page::getUrl();
        pageHintsOn(false);
        $this->get($url);
        $off = $count($url);
        pageHintsOn(true);
        $this->get($url);

        // «Интеграции» asks whether a webhook address exists for its status line, as it did before stage 37 (NF-173);
        // with the hints off even that query is gone.
        expect($count($url))->toBe($off + ($page === ManageIntegrationSettings::class ? 1 : 0), $page);
    }
});

it('names every catalog function that is off after install (HN-07)', function () {
    $off = array_filter(app(FeatureCatalog::class)->all(), fn (Feature $f): bool => $f->area === FeatureArea::Catalog && ! $f->isOn());
    $text = implode(' ', trans('help_pages.catalog.intro'));

    expect(array_keys($off))->toEqualCanonicalizing(['bundles', 'bundle_choice', 'together'])
        ->and($text)->toContain('Комплекты (и выбор модификации в них) и «Купите вместе»');
});

it('has a collapsed block hidden before Alpine starts (no flash on load)', function () {
    $html = $this->get(ManageGeneralSettings::getUrl())->getContent();
    preg_match('/<section[^>]*data-page-help="general".*?<\/section>/s', $html, $block);

    expect($block[0] ?? '')->toMatch('/x-data="\{\s*open: \(\(\) => \{ try \{ return window\.localStorage/')
        ->toMatch('/<ul[^>]*x-cloak/');
});

it('does not repeat the intro of «Что можно включить» in its block (HN-07)', function () {
    $this->get(FeatureOverview::getUrl())
        ->assertSee(__('help_features.page.intro'))
        ->assertDontSee('Здесь ничего не меняется');
});
