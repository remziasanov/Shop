<?php

declare(strict_types=1);

use App\Filament\Concerns\HasPageHelp;
use App\Models\User;
use App\Services\Help\FeatureCatalog;
use App\Settings\B2bSettings;
use App\Settings\HelpSettings;
use App\Settings\IntegrationSettings;
use App\Settings\LegalSettings;
use App\Settings\LoyaltySettings;
use App\Settings\SecuritySettings;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;

/** @return list<class-string> the list page of every resource of the panel */
function resourceListPages(): array
{
    return array_values(array_map(
        fn (string $resource): string => $resource::getPages()['index']->getPage(),
        Filament::getPanel('admin')->getResources(),
    ));
}

/** Every function on, so that every list of the menu opens. */
function everyFunctionOn(): void
{
    foreach (app(FeatureCatalog::class)->all() as $feature) {
        $settings = app($feature->settings);
        $settings->{$feature->property} = true;
        $settings->save();
    }

    foreach ([
        SecuritySettings::class => ['sign_in_journal_seen'],
        LegalSettings::class => ['cookie_journal_seen'],
        B2bSettings::class => ['companies_seen'],
        IntegrationSettings::class => ['webhooks_seen', 'api_seen', 'exchange_seen', 'automation_seen'],
    ] as $class => $properties) {
        $settings = app($class);

        foreach ($properties as $property) {
            $settings->{$property} = true;
        }

        $settings->save();
    }

    // «Приглашения» opens once any invitation was made (LP-45).
    $loyalty = app(LoyaltySettings::class);
    $loyalty->referral_used_at = now()->toDateTimeString();
    $loyalty->save();
}

beforeEach(function () {
    everyFunctionOn();
    $this->actingAs(User::factory()->admin()->create());
});

it('has the «Как это работает» block on every resource list page (HN-12, HN-07)', function () {
    foreach (resourceListPages() as $page) {
        expect(class_uses_recursive($page))->toContain(HasPageHelp::class);

        $id = $page::helpPageId();
        expect(Lang::has('help_pages.'.$id.'.intro'))->toBeTrue($page);
        $lines = trans('help_pages.'.$id.'.intro');

        expect(count($lines))->toBeGreaterThan(0)->toBeLessThanOrEqual(4);

        foreach ($lines as $line) {
            expect(mb_strlen($line))->toBeLessThanOrEqual(110, $id);
        }

        expect($this->get($page::getResource()::getUrl('index'))->status())->toBe(200, $page);
        $this->get($page::getResource()::getUrl('index'))
            ->assertSee('data-page-help="'.$id.'"', false)
            ->assertSee($lines[0]);
    }
});

it('does not repeat the text of the empty list in the block (HN-12)', function () {
    foreach (resourceListPages() as $page) {
        $id = $page::helpPageId();
        $empty = trans('help_lists.'.str_replace('list_', '', $id).'.description');

        expect(trans('help_pages.'.$id.'.intro'))->not->toContain($empty);
    }
});

it('hides the block of a list while the hints are off (HN-01)', function () {
    $settings = app(HelpSettings::class);
    $settings->hints_enabled = false;
    $settings->save();

    foreach (resourceListPages() as $page) {
        $this->get($page::getResource()::getUrl('index'))->assertOk()->assertDontSee('data-page-help', false);
    }
});

it('shows the own texts, not «Ничего не найдено», when a list is just opened (HN-12)', function () {
    foreach (resourceListPages() as $page) {
        $id = str_replace('list_', '', $page::helpPageId());
        $table = Livewire::test($page)->instance()->getTable();

        expect($table->getEmptyStateHeading())->toBe(__('help_lists.'.$id.'.heading'), $page);
    }
});

// The block reads the `help` settings group once (cached in production), whether the hints are on or not.
it('adds no query to a list page (NF-190)', function () {
    $count = function (string $url): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get($url)->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    $hints = function (bool $on): void {
        $settings = app(HelpSettings::class);
        $settings->hints_enabled = $on;
        $settings->save();
    };

    foreach (resourceListPages() as $page) {
        $url = $page::getResource()::getUrl('index');
        $hints(false);
        $this->get($url);
        $off = $count($url);
        $hints(true);
        $this->get($url);

        expect($count($url))->toBe($off, $page);
    }
});
