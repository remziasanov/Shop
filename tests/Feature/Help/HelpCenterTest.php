<?php

declare(strict_types=1);

use App\Filament\Pages\HelpCenter;
use App\Filament\Pages\Settings\FeatureOverview;
use App\Filament\Pages\Settings\ManageB2bSettings;
use App\Filament\Pages\Settings\ManageDeliverySettings;
use App\Filament\Pages\Settings\ManageIntegrationSettings;
use App\Filament\Resources\PriceLists\PriceListResource;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\User;
use App\Services\Help\HelpArticles;
use App\Services\Help\HelpLinks;
use App\Services\Help\HelpRenderer;
use App\Services\Help\HelpSearch;
use App\Services\Help\SettingsTabs;
use App\Settings\B2bSettings;
use App\Settings\HelpSettings;
use Filament\Facades\Filament;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

function helpCenterSetting(bool $on): void
{
    $settings = app(HelpSettings::class);
    $settings->center_enabled = $on;
    $settings->save();
}

/** Queries of a request, once the permissions and settings of the process are warm. */
function helpQueries(string $url): int
{
    test()->get($url)->assertOk();
    DB::enableQueryLog();
    DB::flushQueryLog();
    test()->get($url)->assertOk();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('has a registry entry for every article file and a file, title and text for every entry (NF-190)', function (): void {
    actingAs(User::factory()->admin()->create());
    $articles = app(HelpArticles::class)->all();
    $files = array_map(fn (string $file): string => basename($file, '.md'), glob(resource_path('help/ru/*.md')));

    expect($files)->toEqualCanonicalizing(array_keys($articles))
        ->and(array_keys(trans('help_center.articles')))->toEqualCanonicalizing(array_keys($articles));

    foreach ($articles as $key => $article) {
        expect(is_file($article->path()))->toBeTrue($key)
            ->and(Lang::has('help_center.articles.'.$key))->toBeTrue($key)
            ->and(app(HelpRenderer::class)->html($article))->not->toBe('', $key);

        foreach ($article->pages as $page) {
            expect(class_exists($page))->toBeTrue($key.' '.$page);
        }
    }
});

it('links only to pages, tabs and articles that exist, and holds no addresses (HN-09)', function (): void {
    actingAs(User::factory()->admin()->create());
    $links = app(HelpLinks::class);

    foreach (glob(resource_path('help/ru/*.md')) as $file) {
        $text = (string) file_get_contents($file);
        $name = basename($file);

        preg_match_all('/\]\(\s*([^)\s]*)/', $text, $found);

        foreach ($found[1] as $target) {
            if (str_starts_with($target, 'https://')) {
                continue;
            }

            expect($target)->toMatch('/^(page|article):/', $name.': '.$target)
                ->and($links->exists($target))->toBeTrue($name.': '.$target);
        }

        expect($text)->not->toMatch('#/admin\b|http://|<[a-z]+[ >/]#i', $name);
    }

    expect($links->exists('page:no-such-page'))->toBeFalse()
        ->and($links->exists('page:manage-delivery-settings#nothing'))->toBeFalse()
        ->and($links->exists('article:nothing'))->toBeFalse();
});

it('drops raw HTML and unsafe links of a file (HN-10)', function (): void {
    $html = app(HelpRenderer::class)->convert("# Title\n\n<script>alert(1)</script>\n\n<b onclick=x>bold</b>\n\n[x](javascript:alert(1))");

    expect($html)->not->toContain('<script', 'onclick', 'javascript:')->toContain('<h2>Title</h2>');
});

it('builds the links for the person, with the tab in the address (HN-09)', function (): void {
    actingAs(User::factory()->admin()->create());
    $b2b = app(B2bSettings::class);
    $b2b->contract_prices_enabled = true;
    $b2b->save();

    $html = app(HelpRenderer::class)->html(app(HelpArticles::class)->find('price-lists'));

    expect($html)->toContain('href="'.e(SettingsTabs::url(ManageB2bSettings::class, 'b2b.tabs.contract_prices')).'"')
        ->toContain('href="'.e(PriceListResource::getUrl()).'"');
});

it('opens external links in a new tab and follows no other address (HN-10)', function (): void {
    actingAs(User::factory()->admin()->create());
    $renderer = app(HelpRenderer::class);

    $html = $renderer->present($renderer->convert('[док](https://example.org/a) [путь](/admin/orders) [старый](http://example.org)'));

    expect($html)->toContain('<a href="https://example.org/a" target="_blank" rel="noopener noreferrer">док</a>')
        ->not->toContain('/admin/orders', 'http://example.org')->toContain('путь', 'старый');
});

it('uses every key of lang/ru/help_center.php and has every key the code asks for (NF-187)', function (): void {
    $code = '';

    foreach ([app_path(), resource_path('views')] as $root) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $code .= str_ends_with($file->getFilename(), '.php') ? file_get_contents($file->getPathname()) : '';
        }
    }

    preg_match_all("/'help_center\\.([a-z_.]+?)'/", $code, $found);
    // Built from a value: the article titles and the search groups written out in the provider.
    $used = array_filter($found[1], fn (string $key): bool => ! str_ends_with($key, '.'));
    $defined = array_keys(Arr::dot(Arr::except(trans('help_center'), ['articles'])));

    expect(array_values(array_diff($defined, $used)))->toBe([])
        ->and(array_values(array_diff($used, $defined)))->toBe([]);
});

it('shows a link to a page the person may not open as plain text', function (): void {
    $b2b = app(B2bSettings::class);
    $b2b->contract_prices_enabled = true;
    $b2b->save();
    actingAs(staffWith(['price_lists.view']));

    $html = app(HelpRenderer::class)->html(app(HelpArticles::class)->find('price-lists'));

    expect($html)->toContain('«Продажи → Прайс-листы по договору»')
        ->toContain('contract-price-lists')
        ->not->toContain('manage-b2b-settings');
});

it('shows every article to an administrator and only their own to others (D-433)', function (): void {
    $keys = fn (): array => array_keys(app(HelpArticles::class)->visible());

    actingAs(User::factory()->admin()->create());
    expect($keys())->toEqualCanonicalizing(array_keys(app(HelpArticles::class)->all()));

    actingAs(User::factory()->manager()->create());
    expect($keys())->toContain('orders-reports', 'cron', 'server', 'sign-in', 'hints')
        ->not->toContain('webhooks', 'api', 'security', 'cookie', 'exchange');

    actingAs(staffWith(['settings.integrations.view']));
    expect($keys())->toContain('webhooks', 'server', 'sign-in')
        ->not->toContain('orders-reports', 'cron', 'delivery');
});

it('lists the table of contents by menu group and opens an article (HN-10)', function (): void {
    actingAs(User::factory()->admin()->create());

    $this->get(HelpCenter::getUrl())->assertOk()
        ->assertSeeInOrder([__('shop.navigation.sales'), __('shop.navigation.system')])
        ->assertSee(__('help_center.articles.delivery'))
        ->assertSee(__('help_center.page.search'));

    $this->get(HelpCenter::getUrl(['article' => 'delivery']))->assertOk()
        ->assertSee('Что можно включить сразу')
        ->assertSee(__('help_center.page.back'));
});

it('answers 404 for an article the person may not read and for an unknown one', function (): void {
    actingAs(User::factory()->manager()->create());

    $this->get(HelpCenter::getUrl(['article' => 'security']))->assertNotFound();
    $this->get(HelpCenter::getUrl(['article' => 'no-such']))->assertNotFound();
    $this->get(HelpCenter::getUrl())->assertOk()->assertDontSee(__('help_center.articles.security'));
});

it('searches titles and text with a fragment (HN-10)', function (): void {
    actingAs(User::factory()->admin()->create());

    Livewire::test(HelpCenter::class)
        ->set('query', 'зоны доставки')
        ->assertSee(__('help_center.page.found'))
        ->assertSee(__('help_center.articles.delivery'))
        ->set('query', 'щщщщ')
        ->assertSee(__('help_center.page.nothing'));

    $rows = app(HelpSearch::class)->articles('DaData');
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['article']->key)->toBe('delivery')
        ->and($rows[0]['fragment'])->toContain('DaData');
});

it('does not search the articles the person may not read', function (): void {
    actingAs(User::factory()->manager()->create());

    expect(app(HelpSearch::class)->articles('CommerceML'))->toBe([]);
});

it('hides the page, the «Подробнее» links and the navigation when it is off (HN-10)', function (): void {
    actingAs(User::factory()->admin()->create());
    $this->get(ManageDeliverySettings::getUrl())->assertSee(__('help_center.more'));

    helpCenterSetting(false);

    expect(HelpCenter::canAccess())->toBeFalse();
    $this->get(HelpCenter::getUrl())->assertForbidden();
    $this->get(ManageDeliverySettings::getUrl())->assertOk()->assertDontSee(__('help_center.more'));
    $this->get(HelpCenter::getUrl(['article' => 'delivery']))->assertForbidden();
});

it('links «Подробнее» from a settings page and from a page of a resource (HN-10)', function (): void {
    actingAs(User::factory()->admin()->create());

    $this->get(ManageDeliverySettings::getUrl())
        ->assertSee(__('help_center.more'))
        ->assertSee(e(HelpCenter::getUrl(['article' => 'delivery'])), false);

    $keys = array_map(fn ($a): string => $a->key, app(HelpArticles::class)->about(ListProducts::class));
    expect($keys)->toBe(['bundles']);

    $keys = array_map(fn ($a): string => $a->key, app(HelpArticles::class)->about(ManageIntegrationSettings::class));
    expect($keys)->toBe(['webhooks', 'api', 'exchange', 'automation']);
});

it('adds no query beyond the panel itself (NF-190)', function (): void {
    actingAs(User::factory()->admin()->create());

    $baseline = helpQueries(FeatureOverview::getUrl());

    expect(helpQueries(HelpCenter::getUrl()))->toBeLessThanOrEqual($baseline)
        ->and(helpQueries(HelpCenter::getUrl(['article' => 'delivery'])))->toBeLessThanOrEqual($baseline);
});
