<?php

declare(strict_types=1);

namespace App\Services\Consent;

use App\Enums\CookieConsentAction;
use App\Enums\CookieConsentButton;
use App\Enums\CookieConsentChannel;
use App\Enums\CookieConsentSource;
use App\Enums\SignInIpMode;
use App\Models\CookieConsent;
use App\Models\CookieConsentText;
use App\Services\Access\ViewerContext;
use App\Services\Themes\ActiveTheme;
use App\Services\Users\StaffSignInJournal;
use App\Settings\LegalSettings;
use App\Support\TelegramMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * CK-14, D-387: a line per change of the choice, only while the journal is on. Never a visitor identifier; the address
 * is always masked. A failure to write never breaks the saving of the choice.
 */
final class CookieConsentJournal
{
    public function __construct(
        private readonly ActiveTheme $theme,
        private readonly ViewerContext $viewer,
    ) {}

    public function record(CookieChoice $choice, ?CookieChoice $previous, CookieConsentButton $button, CookieConsentSource $source, Request $request): void
    {
        $legal = app(LegalSettings::class);

        // CK-13: the choice made while looking at a preview is not the visitor's.
        if (! $legal->cookie_journal_enabled || $choice->equals($previous) || $this->theme->isPreview() || $this->viewer->isPreview()) {
            return;
        }

        try {
            $body = (string) json_encode([
                'banner' => $legal->cookie_choice_text,
                'necessary' => $legal->cookie_necessary_text,
                'analytics' => $legal->cookie_analytics_text,
                'marketing' => $legal->cookie_marketing_text,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $hash = hash('sha256', $body);
            $customerId = Auth::guard('customer')->id();

            // One transaction: the cleanup cannot remove the text between the two inserts.
            DB::transaction(function () use ($body, $hash, $choice, $previous, $button, $source, $request, $customerId): void {
                CookieConsentText::query()->insertOrIgnore(['hash' => $hash, 'body' => $body, 'created_at' => now()]);
                CookieConsent::query()->create([
                    'customer_id' => $customerId === null ? null : (int) $customerId,
                    'analytics' => $choice->analytics,
                    'marketing' => $choice->marketing,
                    'action' => $this->action($choice, $previous, $button),
                    'source' => $source,
                    'channel' => TelegramMode::active() ? CookieConsentChannel::Telegram : CookieConsentChannel::Site,
                    'text_hash' => $hash,
                    'ip' => StaffSignInJournal::maskIp($request->ip(), SignInIpMode::Masked),
                    'user_agent' => $request->userAgent() === null ? null : mb_substr((string) $request->userAgent(), 0, 255),
                ]);
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function action(CookieChoice $choice, ?CookieChoice $previous, CookieConsentButton $button): CookieConsentAction
    {
        // Something allowed before is refused now.
        if ($previous !== null && (($previous->analytics && ! $choice->analytics) || ($previous->marketing && ! $choice->marketing))) {
            return CookieConsentAction::Withdraw;
        }

        return match (true) {
            $button === CookieConsentButton::All => CookieConsentAction::AcceptAll,
            $button === CookieConsentButton::Necessary, ! $choice->analytics && ! $choice->marketing => CookieConsentAction::Necessary,
            default => CookieConsentAction::Custom,
        };
    }
}
