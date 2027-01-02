<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/roles.php';

use App\Enums\CheckGroup;
use App\Enums\CheckStatus;
use App\Filament\Pages\HelpCenter;
use App\Filament\Pages\Settings\ManageNotificationSettings;
use App\Filament\Pages\SystemStatus;
use App\Models\User;
use App\Services\Help\FeatureCatalog;
use App\Services\PhoneVerification\PhoneVerificationDoctor;
use App\Services\System\CheckFixes;
use App\Services\System\CheckResult;
use App\Services\System\EnvironmentChecker;
use App\Services\System\Heartbeat;
use App\Services\Telegram\TelegramDoctor;
use App\Settings\HelpSettings;
use App\Settings\IntegrationSettings;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    @unlink(app(Heartbeat::class)->path());
});

afterEach(function (): void {
    @unlink(app(Heartbeat::class)->path());
});

/** Every check the checker can produce, read from its source: a new check cannot slip past the guards below. */
function allCheckKeys(): array
{
    $source = (string) file_get_contents(app_path('Services/System/EnvironmentChecker.php'));
    preg_match_all("/'(\w+)' => fn \(\)/", $source, $listed);
    preg_match_all("/\\\$checks\['(\w+)'\] =/", $source, $conditional);

    return array_values(array_unique([
        ...$listed[1], ...$conditional[1], 'ext_pdo_mysql', ...TelegramDoctor::KEYS, PhoneVerificationDoctor::KEY,
    ]));
}

/** Every switch of the shop on, so the conditional checks and the pages behind switches are there. */
function everythingOn(): void
{
    foreach (app(FeatureCatalog::class)->all() as $feature) {
        $settings = app($feature->settings);
        $settings->{$feature->property} = true;
        $settings->save();
    }

    $integrations = app(IntegrationSettings::class);
    $integrations->webhooks_seen = true;
    $integrations->save();
}

function problem(string $key): CheckResult
{
    return new CheckResult($key, $key, CheckStatus::Warning, 'x');
}

it('assigns every check to a group', function (): void {
    everythingOn();
    $ran = array_map(fn (CheckResult $r) => $r->key, app(EnvironmentChecker::class)->run());

    foreach (array_unique([...allCheckKeys(), ...$ran]) as $key) {
        expect(CheckFixes::group($key))->not->toBeNull("no group for {$key}");
    }
});

it('gives every check a fix link: its page, or the help article «Хостинг и сервер» for the hosting rows', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $server = HelpCenter::getUrl(['article' => 'server']);

    foreach (allCheckKeys() as $key) {
        $family = CheckFixes::family($key);
        $fix = CheckFixes::link(problem($key));

        expect($fix)->not->toBeNull("{$key} needs a fix link or a hosting reason");

        if (array_key_exists($family, CheckFixes::HOSTING)) {
            expect($fix->url())->toBe($server, $key);
        } else {
            expect($fix->url())->not->toBe($server, "{$key} is fixed in the admin panel, not in the hosting");
        }
    }

    foreach (array_keys(CheckFixes::HOSTING) as $key) {
        expect(CheckFixes::group($key === 'extension' ? 'ext_gd' : $key))->not->toBeNull("stale hosting entry {$key}");
    }
});

it('hides the hosting link while the help is off', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $help = app(HelpSettings::class);
    $help->center_enabled = false;
    $help->save();

    expect(CheckFixes::link(problem('php_version'))?->allowed())->toBeFalse();

    $this->get(SystemStatus::getUrl())->assertOk()->assertDontSee(HelpCenter::getUrl(['article' => 'server']), false);
});

it('links nothing from a row that is fine', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    expect(CheckFixes::link(new CheckResult('order_notifications', 'x', CheckStatus::Ok, 'x')))->toBeNull();
});

it('opens every fix link for the Administrator', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    everythingOn();

    foreach (allCheckKeys() as $key) {
        $fix = CheckFixes::link(problem($key));

        if ($fix === null) {
            continue;
        }

        expect($fix->allowed())->toBeTrue("{$key} is hidden from the Administrator");
        expect($this->followingRedirects()->get($fix->url())->status())->toBe(200, $key.': '.$fix->url());
    }

    $never = new CheckResult('feed_build', 'x', CheckStatus::Warning, __('system.values.never'));
    expect(CheckFixes::link($never)?->url())->toBe(route('admin.help.cron'));

    // A fallback behind a switch that never was on is not linked; whatever is accessible must open.
    foreach (CheckFixes::targets() as $targets) {
        foreach (array_filter($targets, fn (string $target): bool => $target::canAccess()) as $target) {
            expect($this->get($target::getUrl())->status())->toBe(200, $target);
        }
    }
});

it('shows a row without the link to a role that may not open the page', function (): void {
    $this->actingAs(staffWith(['system.view']));

    $row = collect(app(SystemStatus::class)->getResults())->firstWhere('key', 'order_notifications');

    expect($row->status)->toBe(CheckStatus::Warning)
        ->and($row->fix?->allowed())->toBeFalse();

    $this->get(SystemStatus::getUrl())->assertOk()
        ->assertSee('Уведомления о заказах')
        ->assertDontSee(ManageNotificationSettings::getUrl(), false);
});

it('shows the link to the Administrator and keeps the cron link of the scheduler row', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    $this->get(SystemStatus::getUrl())->assertOk()
        ->assertSee('href="'.ManageNotificationSettings::getUrl().'"', false)
        ->assertSee('href="'.route('admin.help.cron').'"', false);
});

it('puts the rows under the headings of their groups, in order', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    $html = (string) $this->get(SystemStatus::getUrl())->assertOk()
        ->assertSeeInOrder([CheckGroup::Server->label(), CheckGroup::Shop->label(), CheckGroup::Features->label()])
        ->getContent();

    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8">'.$html);
    $xpath = new DOMXPath($dom);
    $rows = fn (CheckGroup $group): array => array_map(
        fn (DOMElement $row): string => $row->getAttribute('data-check'),
        iterator_to_array($xpath->query('//table[@data-group="'.$group->value.'"]//tr[@data-check]')),
    );

    expect($rows(CheckGroup::Server))->toContain('php_version', 'database', 'scheduler')
        ->and($rows(CheckGroup::Shop))->toContain('order_notifications', 'legal_pages', 'staff_roles')
        ->and($rows(CheckGroup::Features))->toContain('reviews', 'blog', 'warehouse')
        ->and($xpath->query('//table[@data-group]/caption')->length)->toBe(3);
});

it('asks the database no more than before the groups (NF-190)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $this->get(SystemStatus::getUrl())->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get(SystemStatus::getUrl())->assertOk();

    // The count of the same page before the groups and the fix links were added.
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(19);
});

it('asks the database no more than before the groups for a role with a few rights, whose links check access (NF-190)', function (): void {
    $this->actingAs(staffWith(['system.view', 'dashboard.view', 'settings.delivery.view', 'settings.delivery.update', 'settings.marketing.view', 'settings.marketing.update', 'products.view']));
    $this->get(SystemStatus::getUrl())->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get(SystemStatus::getUrl())->assertOk();

    // 18 on main for the same role: the rights are cached, so the access checks of the links cost nothing.
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(18);
});
