<?php

declare(strict_types=1);

use App\Enums\CheckStatus;
use App\Enums\FeedBuildStatus;
use App\Models\FeedBuild;
use App\Models\IndexNowUrl;
use App\Services\System\CheckResult;
use App\Services\System\Cleanup;
use App\Services\System\EnvironmentChecker;
use App\Settings\MarketingSettings;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
});

function feedCheck(string $key): CheckResult
{
    return collect(app(EnvironmentChecker::class)->run())->firstWhere('key', $key);
}

it('reports the last feed build and the IndexNow queue in shop:doctor (NF-79)', function (): void {
    expect(feedCheck('feed_build')->value)->toBe(__('system.values.off'))
        ->and(feedCheck('indexnow_queue')->value)->toBe(__('system.values.off'));

    setSettings(MarketingSettings::class, ['feed_enabled' => true, 'indexnow_enabled' => true]);
    expect(feedCheck('feed_build')->status)->toBe(CheckStatus::Warning);

    FeedBuild::factory()->create(['status' => FeedBuildStatus::Failed, 'error' => 'boom']);
    IndexNowUrl::factory()->count(2)->create();
    expect(feedCheck('feed_build')->status)->toBe(CheckStatus::Warning)
        ->and(feedCheck('feed_build')->hint)->toBe('boom')
        ->and(feedCheck('indexnow_queue')->value)->toBe('2')
        ->and(feedCheck('indexnow_queue')->status)->toBe(CheckStatus::Ok);

    setSettings(MarketingSettings::class, ['indexnow_paused_until' => now()->addHour()->toIso8601String()]);
    expect(feedCheck('indexnow_queue')->status)->toBe(CheckStatus::Warning);
});

it('cleans old part files, extra build rows and old IndexNow rows (NF-75, FD-09, FD-21)', function (): void {
    $disk = Storage::disk('local');
    $disk->put('feeds/tmp/old.part', 'x');
    $disk->put('feeds/tmp/new.part', 'x');
    $disk->put('feeds/.yml-old.tmp', 'x');
    $disk->put('feeds/yml.xml', 'x');
    touch($disk->path('feeds/tmp/old.part'), now()->subDays(2)->getTimestamp());
    touch($disk->path('feeds/.yml-old.tmp'), now()->subDays(2)->getTimestamp());
    touch($disk->path('feeds/yml.xml'), now()->subDays(2)->getTimestamp());
    FeedBuild::factory()->count(32)->create();
    IndexNowUrl::factory()->create(['path' => '/old-queued', 'created_at' => now()->subDays(8)]);
    IndexNowUrl::factory()->sent()->create(['path' => '/old-sent', 'created_at' => now()->subDays(9), 'sent_at' => now()->subDays(8)]);
    IndexNowUrl::factory()->sent()->create(['path' => '/recently-sent', 'created_at' => now()->subDays(9), 'sent_at' => now()->subDay()]);
    IndexNowUrl::factory()->create(['path' => '/fresh']);

    $summary = app(Cleanup::class)->run(microtime(true) + 45);

    expect($summary['feed'])->toBe(4)
        ->and($summary['indexnow'])->toBe(2)
        ->and($disk->files('feeds/tmp'))->toBe(['feeds/tmp/new.part'])
        ->and($disk->files('feeds'))->toBe(['feeds/yml.xml'])
        ->and(FeedBuild::query()->count())->toBe(30)
        ->and(IndexNowUrl::query()->orderBy('path')->pluck('path')->all())->toBe(['/fresh', '/recently-sent']);
});
