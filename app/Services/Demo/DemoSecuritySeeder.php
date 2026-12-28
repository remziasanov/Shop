<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\CookieConsentAction;
use App\Enums\CookieConsentChannel;
use App\Enums\CookieConsentSource;
use App\Enums\StaffSignInChannel;
use App\Enums\StaffSignInMethod;
use App\Enums\StaffSignInReason;
use App\Enums\StaffSignInResult;
use App\Models\CookieConsent;
use App\Models\CookieConsentText;
use App\Models\StaffSignIn;
use App\Services\Consent\CookieChoice;
use App\Services\Consent\CookieConsentJournal;
use App\Services\Users\StaffSignInJournal;
use Illuminate\Support\Carbon;

/**
 * NF-171: something to look at once the owner switches the journals of stage 35 on: 40 sign-in lines of made-up staff
 * members and 30 consent lines of guests. No switch is turned on, no account or secret is made; the addresses are of the
 * documentation ranges. The lines are recognised by their login hashes and browser mark, so `--fresh` removes only them.
 */
final class DemoSecuritySeeder
{
    public const SIGN_INS = 40;

    public const CONSENTS = 30;

    /** Mark in the browser line of the demo consent rows. */
    private const BROWSER_MARK = 'ShopDemo/1.0';

    private const BROWSERS = [
        'Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/128.0 Safari/537.36 ',
        'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) AppleWebKit/605.1.15 Version/17.0 Mobile Safari/604.1 ',
        'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/128.0 Mobile Safari/537.36 ',
        'Mozilla/5.0 (Macintosh) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15 ',
    ];

    public function __construct(
        private readonly StaffSignInJournal $signIns,
        private readonly CookieConsentJournal $consents,
    ) {}

    public function run(): void
    {
        $this->seedSignIns();
        $this->seedConsents();
    }

    public function fresh(): void
    {
        StaffSignIn::query()->whereIn('login_hash', $this->logins())->delete();

        $demo = CookieConsent::query()->whereNull('customer_id')->where('user_agent', 'like', '%'.self::BROWSER_MARK);
        $texts = (clone $demo)->distinct()->pluck('text_hash')->all();
        $demo->delete();
        CookieConsentText::query()->whereIn('hash', $texts)->whereNotIn('hash', CookieConsent::query()->select('text_hash'))->delete();
    }

    /** @return list<string> */
    private function logins(): array
    {
        return array_map(fn (int $i): string => StaffSignInJournal::loginHash("demo-staff-{$i}@example.com"), range(1, 4));
    }

    private function seedSignIns(): void
    {
        $logins = $this->logins();

        if (StaffSignIn::query()->whereIn('login_hash', $logins)->exists()) {
            return;
        }

        $now = Carbon::now();

        for ($n = 0; $n < self::SIGN_INS; $n++) {
            // Mostly successes; a few wrong passwords and codes, one lockout and one new device.
            [$result, $method, $reason] = match (true) {
                $n === 7 => [StaffSignInResult::Locked, null, StaffSignInReason::AccountLocked],
                $n % 9 === 4 => [StaffSignInResult::Failed, null, StaffSignInReason::PasswordMismatch],
                $n % 13 === 5 => [StaffSignInResult::Failed, null, StaffSignInReason::Code],
                $n % 5 === 0 => [StaffSignInResult::Success, StaffSignInMethod::Code, null],
                default => [StaffSignInResult::Success, StaffSignInMethod::PasswordOnly, null],
            };

            $this->signIns->demo([
                'user_id' => null,
                'login_hash' => $logins[$n % count($logins)],
                'channel' => StaffSignInChannel::Admin,
                'result' => $result,
                'method' => $method,
                'reason' => $reason,
                'ip' => ($n % 2 === 0 ? '203.0.113.' : '198.51.100.').(10 + $n),
                'device_hash' => $result === StaffSignInResult::Success ? StaffSignInJournal::deviceHash('demo-device-'.($n % count($logins))) : null,
                'new_device' => $n === 12,
                'user_agent' => self::BROWSERS[$n % count(self::BROWSERS)].self::BROWSER_MARK,
                'created_at' => $now->copy()->subHours(17 * $n + 1),
            ]);
        }
    }

    private function seedConsents(): void
    {
        if (CookieConsent::query()->whereNull('customer_id')->where('user_agent', 'like', '%'.self::BROWSER_MARK)->exists()) {
            return;
        }

        $now = Carbon::now();

        for ($n = 0; $n < self::CONSENTS; $n++) {
            [$choice, $action] = match ($n % 5) {
                0, 1 => [new CookieChoice(true, true), CookieConsentAction::AcceptAll],
                2 => [new CookieChoice(false, false), CookieConsentAction::Necessary],
                3 => [new CookieChoice(true, false), CookieConsentAction::Custom],
                default => [new CookieChoice(false, false), CookieConsentAction::Withdraw],
            };

            $this->consents->demo(
                $choice,
                $action,
                $action === CookieConsentAction::Withdraw ? CookieConsentSource::Page : CookieConsentSource::Banner,
                $n % 7 === 3 ? CookieConsentChannel::Telegram : CookieConsentChannel::Site,
                '192.0.2.'.(20 + $n),
                self::BROWSERS[$n % count(self::BROWSERS)].self::BROWSER_MARK,
                $now->copy()->subHours(11 * $n + 2),
            );
        }
    }
}
