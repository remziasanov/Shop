<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Services\Certificates\CertificateFeatures;
use App\Services\Reports\CertificateLiabilities;
use App\Services\Reports\ReportPeriod;
use App\Services\Users\PermissionService;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * «Отчёты → Обязательства» (GC-33): what the shop owes to the holders of certificates. `reports.view`; visible while
 * certificates are on (the points block follows with them).
 */
class Liabilities extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static ?int $navigationSort = 31;

    protected static ?string $slug = 'liabilities';

    protected string $view = 'filament.pages.liabilities';

    #[Url]
    public string $period = '30d';

    #[Url]
    public ?string $from = null;

    #[Url]
    public ?string $to = null;

    public static function canAccess(): bool
    {
        return app(CertificateFeatures::class)->enabled() && app(PermissionService::class)->allowsCurrent('reports.view');
    }

    /** Every Livewire request needs the right (NF-82). */
    public function boot(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('shop.navigation.sales');
    }

    public static function getNavigationLabel(): string
    {
        return __('reports.liabilities.title');
    }

    public function getTitle(): string
    {
        return __('reports.liabilities.title');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $range = ReportPeriod::make($this->period, $this->from, $this->to);

        return ['range' => $range, 'certificates' => app(CertificateLiabilities::class)->for($range)];
    }
}
