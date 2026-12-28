<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Enums\SignInIpMode;
use App\Enums\StaffSecurityNotice;
use App\Enums\StaffSignInChannel;
use App\Enums\StaffSignInMethod;
use App\Enums\StaffSignInReason;
use App\Enums\StaffSignInResult;
use App\Models\StaffSignIn;
use App\Models\User;
use App\Settings\SecuritySettings;
use App\Support\DeviceLabel;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The staff sign-in journal (LJ-01…LJ-09). Never records a password, a code, a typed e-mail of an unknown login or
 * the value of the device cookie. A failure to write never breaks the sign-in.
 */
final class StaffSignInJournal
{
    /** LJ-08: the known device cookie, path `/` (D-389). */
    public const COOKIE = 'shop_staff_device';

    public const COOKIE_DAYS = 400;

    /** Session key of the line of the current session, to mark it in the own list. */
    public const SESSION_KEY = 'staff_sign_in_id';

    public function __construct(private readonly StaffSecurityNotifier $notifier) {}

    public function enabled(): bool
    {
        return app(SecuritySettings::class)->sign_in_journal_enabled;
    }

    public static function loginHash(string $email): string
    {
        return hash_hmac('sha256', mb_strtolower(trim($email)), self::key('staff-sign-in'));
    }

    public static function deviceHash(string $value): string
    {
        return hash_hmac('sha256', $value, self::key('staff-device'));
    }

    /**
     * The device cookie of the browser, when it is one of ours.
     */
    public function deviceValue(): ?string
    {
        $value = request()->cookie(self::COOKIE);

        return is_string($value) && preg_match('/^[0-9a-f]{64}$/', $value) === 1 ? $value : null;
    }

    /**
     * LJ-11: has this account signed in successfully with this device before?
     */
    public function isKnownDevice(string $loginHash): bool
    {
        $value = $this->deviceValue();

        if ($value === null || ! $this->enabled()) {
            return false;
        }

        try {
            return StaffSignIn::query()
                ->where('login_hash', $loginHash)
                ->where('device_hash', self::deviceHash($value))
                ->where('result', StaffSignInResult::Success->value)
                ->exists();
        } catch (Throwable $e) {
            $this->warn($e);

            return false;
        }
    }

    public function success(User $user, StaffSignInMethod $method, StaffSignInChannel $channel = StaffSignInChannel::Admin): void
    {
        if (! $this->enabled()) {
            return;
        }

        $this->safely(function () use ($user, $method, $channel): void {
            $deviceHash = null;
            $newDevice = false;
            $history = 0;

            if ($channel === StaffSignInChannel::Admin) {
                $deviceHash = self::deviceHash($this->deviceValue() ?? $this->issueDeviceCookie());
                $seen = DB::table('staff_sign_ins')
                    ->where('user_id', $user->id)
                    ->where('result', StaffSignInResult::Success->value)
                    ->selectRaw('count(*) as total, sum(case when device_hash = ? then 1 else 0 end) as same', [$deviceHash])
                    ->first();
                $history = (int) ($seen->total ?? 0);
                $newDevice = (int) ($seen->same ?? 0) === 0;
            }

            $line = $this->write([
                'user_id' => $user->id,
                'login_hash' => self::loginHash($user->email),
                'channel' => $channel,
                'result' => StaffSignInResult::Success,
                'method' => $method,
                'device_hash' => $deviceHash,
                'new_device' => $newDevice,
            ]);

            if ($channel === StaffSignInChannel::Admin) {
                session()->put(self::SESSION_KEY, $line->id);
            }

            // LJ-09: the very first recorded sign-in of an account tells nobody.
            if ($newDevice && $history > 0 && app(SecuritySettings::class)->new_device_notice) {
                $this->notifier->notify($user, StaffSecurityNotice::NewDevice, [
                    'device' => DeviceLabel::of($line->user_agent),
                    'ip' => $line->ip,
                ]);
            }
        });
    }

    /**
     * `login_hash` is made of the stored e-mail of the account found, so every spelling of it is one login (LJ-02).
     */
    public function failure(?User $user, string $email, StaffSignInReason $reason): void
    {
        if (! $this->enabled()) {
            return;
        }

        $this->safely(function () use ($user, $email, $reason): void {
            $this->write([
                'user_id' => $user?->id,
                'login_hash' => self::loginHash($user->email ?? $email),
                'channel' => StaffSignInChannel::Admin,
                'result' => StaffSignInResult::Failed,
                'reason' => $reason,
            ]);
        });
    }

    /**
     * An attempt refused by the lockout: at most one line a minute per account and network (LJ-03).
     */
    public function locked(?User $user, string $email, StaffSignInReason $reason): void
    {
        if (! $this->enabled()) {
            return;
        }

        $this->safely(function () use ($user, $email, $reason): void {
            $loginHash = self::loginHash($user->email ?? $email);

            if (! Cache::add('staff-lock-log:'.$reason->value.':'.($reason === StaffSignInReason::NetworkLocked ? (string) request()->ip() : $loginHash), true, 60)) {
                return;
            }

            $this->write([
                'user_id' => $user?->id,
                'login_hash' => $loginHash,
                'channel' => StaffSignInChannel::Admin,
                'result' => StaffSignInResult::Locked,
                'reason' => $reason,
            ]);
        });
    }

    /**
     * NF-171: one made-up line of the demo data, whatever the switch says. The address is kept as the current mode
     * would keep it.
     *
     * @param  array<string, mixed>  $values  including `ip` and `created_at`
     */
    public function demo(array $values): void
    {
        $values['ip'] = self::maskIp($values['ip'] ?? null, app(SecuritySettings::class)->sign_in_ip_mode);

        $this->write($values);
    }

    /**
     * LJ-04: the address as the current mode keeps it.
     */
    public static function maskIp(?string $ip, SignInIpMode $mode): ?string
    {
        if ($ip === null || $ip === '' || $mode === SignInIpMode::None) {
            return null;
        }

        if ($mode === SignInIpMode::Full) {
            return mb_substr($ip, 0, 45);
        }

        $packed = @inet_pton($ip);

        if ($packed === false) {
            return null;
        }

        $masked = strlen($packed) === 4
            ? substr($packed, 0, 3)."\0"
            : substr($packed, 0, 6).str_repeat("\0", 10);

        $result = inet_ntop($masked);

        return $result === false ? null : $result;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function write(array $values): StaffSignIn
    {
        $userAgent = request()->userAgent();

        return StaffSignIn::query()->create($values + [
            'ip' => self::maskIp(request()->ip(), app(SecuritySettings::class)->sign_in_ip_mode),
            'user_agent' => $userAgent === null ? null : Str::limit($userAgent, 252),
            'new_device' => false,
            'created_at' => now(),
        ]);
    }

    private function issueDeviceCookie(): string
    {
        $value = bin2hex(random_bytes(32));

        Cookie::queue(Cookie::make(self::COOKIE, $value, self::COOKIE_DAYS * 24 * 60, '/', null, request()->isSecure(), true, false, 'lax'));

        return $value;
    }

    private function safely(Closure $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            $this->warn($e);
        }
    }

    private function warn(Throwable $e): void
    {
        // The class only: the message of a query error could carry values of the request.
        Log::warning('Staff sign-in journal failed.', ['exception' => $e::class]);
    }

    private static function key(string $purpose): string
    {
        return hash_hmac('sha256', $purpose, (string) config('app.key'), true);
    }
}
