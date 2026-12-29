<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('shop:heartbeat')->everyMinute()->withoutOverlapping(10);

// PR-02: promo start/end passes within 15 minutes; nightly full rebuild as a safety net (TZ section 8).
Schedule::command('shop:recalc-prices --boundaries')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('shop:recalc-prices --all')->dailyAt('03:10')->withoutOverlapping(10);

// SF-53: expire overdue reservations and return their stock (TZ section 8).
Schedule::command('shop:expire-reservations')->everyFiveMinutes()->withoutOverlapping(10);

// BS-06, NF-70: «Сообщить о поступлении», a sweep over the waiting requests (at most 40 s per run).
Schedule::command('shop:notify-back-in-stock')->everyFiveMinutes()->withoutOverlapping(10);

// FL-11, FL-12: facets of the category pages without filters are built in the queue, not by the first visitor (D-165).
Schedule::command('shop:warm-facets')->everyMinute()->withoutOverlapping(10);

// SF-82: the sitemap is rebuilt daily (and after an import by a queued job).
Schedule::command('shop:sitemap')->dailyAt('04:20')->withoutOverlapping(10);

// FD-10, FD-20: the product feed rebuild (queues a job chain when the period has passed) and one IndexNow batch.
Schedule::command('shop:feed')->hourlyAt(25)->withoutOverlapping(10);
Schedule::command('shop:indexnow')->everyTenMinutes()->withoutOverlapping(10);

// Stage 6: Telegram warning about reservations expiring within 6 hours, once per reservation (TZ section 8).
Schedule::command('shop:notify-expiring-reservations')->hourly()->withoutOverlapping(10);

// CG-17: the wholesale price lists of the customer groups, one queued job chain per group (TZ section 8).
Schedule::command('shop:build-price-lists')->dailyAt('04:30')->withoutOverlapping(10);

// Nightly housekeeping: old carts, import/export files, abandoned uploads (TZ section 8).
Schedule::command('shop:cleanup')->dailyAt('04:40')->withoutOverlapping(10);

// Customer accounts (stage 9): anonymization after the cancel period (CA-16), accounts that never confirmed their
// address (CA-24), expired e-mail codes (CA-04). Staggered between the heavy tasks above, each well under 40 s; the
// times differ from the table in TZ section 8 on purpose (D-215).
Schedule::command('shop:anonymize-customers')->dailyAt('03:30')->withoutOverlapping(10);
Schedule::command('shop:purge-unverified-customers')->dailyAt('03:50')->withoutOverlapping(10);
Schedule::command('shop:purge-customer-codes')->dailyAt('04:05')->withoutOverlapping(10);

// VR-06: reconcile card aggregates (stock, prices) with their variants; staggered after the nightly price rebuild.
Schedule::command('shop:variants-rollup')->dailyAt('03:40')->withoutOverlapping(10);

// TG-12: old webhook updates, spent link tokens, messages and abandoned Telegram accounts.
Schedule::command('shop:telegram-prune')->dailyAt('04:15')->withoutOverlapping(10);

// PV-09: daily check of the phone verification provider balance (one HTTP call; the warning is queued).
Schedule::command('shop:phone-verification-balance')->dailyAt('05:10')->withoutOverlapping(10);

// RP-07, NF-83: sales reports, queue the recalculation of dirty days and re-mark the last 35 days at night (D-236).
// Both do nothing while the reports are off.
Schedule::command('shop:reports')->cron('4-59/10 * * * *')->withoutOverlapping(10);
Schedule::command('shop:reports --refresh=35')->dailyAt('02:40')->withoutOverlapping(10);

// RV-28: review reminders, 10:00–20:00 of the application time zone. Does nothing while reviews or reminders are off.
Schedule::command('shop:review-requests')->hourlyAt(35)->between('10:00', '20:00')->withoutOverlapping(10);

// NF-99: scheduled articles and collection periods, warm collection numbers. Does nothing while both are off.
Schedule::command('shop:content')->cron('7-59/10 * * * *')->withoutOverlapping(10);

// LS-06, NF-108: the daily «low stock» digest, sent by the first run not earlier than the chosen hour. Does nothing while
// the thresholds or both channels are off.
Schedule::command('shop:low-stock')->cron('12 * * * *')->withoutOverlapping(10);

// ML-02, NF-117: queues advertising messages within the limits. Does nothing while every marketing feature is off.
Schedule::command('shop:mailings')->cron('3-59/5 * * * *')->withoutOverlapping(10);

// SG-06, NF-117: customer figures and segment builds. Does nothing while segments and chains are off.
Schedule::command('shop:segments')->dailyAt('02:22')->withoutOverlapping(10);

// AC-04, TC-05, ML-10: plans cart reminders and chains. Does nothing while every marketing feature is off.
Schedule::command('shop:reengage')->hourlyAt(42)->withoutOverlapping(10);

// NF-128: interrupted pickup point synchronisations (later: shipments and tracking); the points are loaded at night.
// Both do nothing while the delivery services are off.
Schedule::command('shop:delivery')->cron('6-59/10 * * * *')->withoutOverlapping(10);
Schedule::command('shop:delivery --sync-points')->dailyAt('01:51')->withoutOverlapping(10);

// BN-14, NF-140: the caches of bundles (availability, reason, calculated price). Nothing while bundles are off.
Schedule::command('shop:bundles')->cron('8-59/10 * * * *')->withoutOverlapping(10);

// NF-150: expiry of gift certificates (later: points). Nothing while the features are off.
Schedule::command('shop:loyalty')->hourlyAt(51)->withoutOverlapping(10);

// NF-175: the webhook sweep (later: exchange sources and rule digests). Only queues work; no query while no
// integration was ever switched on.
Schedule::command('shop:integrations')->cron('9-59/10 * * * *')->withoutOverlapping(10);

// NF-175: daily notices of stage 36 (API token expiry; later: deferred payment). Only queues work; no query while the
// functions were never switched on.
Schedule::command('shop:b2b')->dailyAt('05:20')->withoutOverlapping(10);

// Failed queue jobs are kept for a week (TZ section 8).
// schedule:run executes due tasks one after another within a minute, so the heavy daily tasks are staggered
// (03:10, 03:40, 04:15, 04:20, 04:30, 04:40, 04:50), each within ~50 s (D-059).
Schedule::command('queue:prune-failed --hours=168')->dailyAt('04:50')->withoutOverlapping(10);
