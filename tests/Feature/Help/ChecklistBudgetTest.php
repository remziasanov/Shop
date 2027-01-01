<?php

declare(strict_types=1);

use App\Filament\Pages\Dashboard;
use App\Models\User;
use App\Services\System\Heartbeat;
use App\Settings\HelpSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/../../Support/help.php';

beforeEach(function (): void {
    Cache::flush();
    app(Heartbeat::class)->touch();
});

afterEach(fn () => @unlink(app(Heartbeat::class)->path()));

/** Queries of one dashboard page, after a first view has filled the settings and permission caches. */
function dashboardQueries(bool $enabled, bool $hidden = false): int
{
    $help = app(HelpSettings::class);
    $help->checklist_enabled = $enabled;
    $help->checklist_hidden = $hidden;
    $help->save();

    test()->get(Dashboard::getUrl())->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->get(Dashboard::getUrl())->assertOk();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('costs at most 7 extra queries while unfinished and none when hidden or off (NF-184)', function (): void {
    actingAs(User::factory()->admin()->create());
    $off = dashboardQueries(false);

    expect(dashboardQueries(true, hidden: true) - $off)->toBe(0)
        ->and(dashboardQueries(true) - $off)->toBeGreaterThan(0)->toBeLessThanOrEqual(7);
});

it('costs nothing once everything is done (NF-184)', function (): void {
    actingAs(User::factory()->admin()->create());
    completeShop();
    $off = dashboardQueries(false);

    // The legal pages warning of the dashboard is gone with the template text, so the two runs differ only here.
    expect(dashboardQueries(true) - $off)->toBe(0);
});
