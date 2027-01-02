<?php

declare(strict_types=1);

namespace App\Filament\Resources\CookieConsents\Pages;

use App\Enums\CookieConsentAction;
use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\CookieConsents\CookieConsentResource;
use App\Models\CookieConsent;
use Filament\Resources\Pages\ListRecords;

class ListCookieConsents extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = CookieConsentResource::class;

    public static function helpPageId(): string
    {
        return 'list_cookie_consents';
    }

    /**
     * CK-15: the choices of the last 30 days.
     */
    public function getSubheading(): string
    {
        $counts = CookieConsent::query()
            ->where('created_at', '>=', now()->subDays(30))
            ->selectRaw('action, count(*) as total')
            ->groupBy('action')
            ->toBase()
            ->pluck('total', 'action');

        return __('cookies.journal.summary', [
            'all' => (int) ($counts[CookieConsentAction::AcceptAll->value] ?? 0),
            'necessary' => (int) ($counts[CookieConsentAction::Necessary->value] ?? 0),
            'custom' => (int) ($counts[CookieConsentAction::Custom->value] ?? 0),
        ]);
    }
}
