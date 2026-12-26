<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Services\Certificates\CertificateFeatures;
use App\Services\Promo\AttemptScope;
use App\Services\Promo\PromoAttemptGuard;
use App\Services\Users\PermissionService;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * GC-11: a dashboard warning when certificate codes are probably being guessed (200 failures an hour over the site).
 * Reads the cache only.
 */
class CertificateGuessWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return app(CertificateFeatures::class)->enabled()
            && app(PermissionService::class)->allowsCurrent('gift_certificates.view')
            && app(PromoAttemptGuard::class)->siteFailures() >= AttemptScope::SITE_WARNING;
    }

    protected function getStats(): array
    {
        return [
            Stat::make(__('certificates.guessing.title'), (string) app(PromoAttemptGuard::class)->siteFailures())
                ->description(__('certificates.guessing.hint'))
                ->color('danger'),
        ];
    }
}
