<?php

declare(strict_types=1);

use App\Console\Commands\CleanupCommand;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/**
 * The scheduler table of TZ section 8: command => cron expression.
 */
dataset('schedule table', [
    'shop:heartbeat' => ['shop:heartbeat', '* * * * *'],
    'shop:expire-reservations' => ['shop:expire-reservations', '*/5 * * * *'],
    'shop:notify-back-in-stock' => ['shop:notify-back-in-stock', '*/5 * * * *'],
    'shop:notify-expiring-reservations' => ['shop:notify-expiring-reservations', '0 * * * *'],
    'shop:recalc-prices --boundaries' => ['shop:recalc-prices --boundaries', '*/15 * * * *'],
    'shop:recalc-prices --all' => ['shop:recalc-prices --all', '10 3 * * *'],
    'shop:warm-facets' => ['shop:warm-facets', '* * * * *'],
    'shop:sitemap' => ['shop:sitemap', '20 4 * * *'],
    'shop:cleanup' => ['shop:cleanup', '40 4 * * *'],
    'queue:prune-failed' => ['queue:prune-failed --hours=168', '50 4 * * *'],
    'shop:anonymize-customers' => ['shop:anonymize-customers', '30 3 * * *'],
    'shop:purge-unverified-customers' => ['shop:purge-unverified-customers', '50 3 * * *'],
    'shop:purge-customer-codes' => ['shop:purge-customer-codes', '5 4 * * *'],
    'shop:variants-rollup' => ['shop:variants-rollup', '40 3 * * *'],
    'shop:build-price-lists' => ['shop:build-price-lists', '30 4 * * *'],
    'shop:telegram-prune' => ['shop:telegram-prune', '15 4 * * *'],
    'shop:phone-verification-balance' => ['shop:phone-verification-balance', '10 5 * * *'],
    'shop:feed' => ['shop:feed', '25 * * * *'],
    'shop:indexnow' => ['shop:indexnow', '*/10 * * * *'],
    'shop:reports' => ['shop:reports', '4-59/10 * * * *'],
    'shop:reports --refresh=35' => ['shop:reports --refresh=35', '40 2 * * *'],
    'shop:review-requests' => ['shop:review-requests', '35 * * * *'],
    'shop:content' => ['shop:content', '7-59/10 * * * *'],
    'shop:low-stock' => ['shop:low-stock', '12 * * * *'],
    'shop:mailings' => ['shop:mailings', '3-59/5 * * * *'],
    'shop:segments' => ['shop:segments', '22 2 * * *'],
    'shop:reengage' => ['shop:reengage', '42 * * * *'],
    'shop:delivery' => ['shop:delivery', '6-59/10 * * * *'],
    'shop:delivery --sync-points' => ['shop:delivery --sync-points', '51 1 * * *'],
    'shop:bundles' => ['shop:bundles', '8-59/10 * * * *'],
    'shop:loyalty' => ['shop:loyalty', '51 * * * *'],
    'shop:integrations' => ['shop:integrations', '9-59/10 * * * *'],
    'shop:b2b' => ['shop:b2b', '20 5 * * *'],
]);

it('registers every scheduled command exactly once with a 10 minute overlap mutex', function (string $command, string $expression): void {
    $events = collect(app(Schedule::class)->events())
        // Exact ending: «shop:reports» must not also match «shop:reports --refresh=35».
        ->filter(fn (Event $event): bool => str_ends_with((string) $event->command, ' '.$command));

    expect($events)->toHaveCount(1);

    $event = $events->first();
    expect($event->expression)->toBe($expression)
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(10);
})->with('schedule table');

it('has no scheduled entries beyond the table', function (): void {
    expect(app(Schedule::class)->events())->toHaveCount(33);
});

it('keeps scheduled commands within the one-minute budget', function (): void {
    expect(CleanupCommand::BUDGET_SECONDS)->toBeLessThanOrEqual(50);
});
