<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\SignInIpMode;
use App\Models\StaffSignIn;
use App\Services\Users\StaffSignInJournal;
use App\Settings\SecuritySettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * LJ-04: applies the current address mode to the lines already collected, in batches, up to 25 seconds a step.
 */
class TrimSignInAddresses implements ShouldQueue
{
    use Queueable;

    public const BATCH = 500;

    public const STEP_SECONDS = 25;

    public int $timeout = 30;

    public function __construct(public readonly int $afterId = 0) {}

    public function handle(SecuritySettings $settings): void
    {
        $mode = $settings->sign_in_ip_mode;

        if ($mode === SignInIpMode::Full) {
            return;
        }

        $deadline = microtime(true) + self::STEP_SECONDS;
        $last = $this->afterId;

        while (microtime(true) < $deadline) {
            $lines = StaffSignIn::query()->where('id', '>', $last)->whereNotNull('ip')->orderBy('id')->limit(self::BATCH)->get(['id', 'ip']);

            if ($lines->isEmpty()) {
                return;
            }

            foreach ($lines as $line) {
                $ip = StaffSignInJournal::maskIp($line->ip, $mode);

                if ($ip !== $line->ip) {
                    StaffSignIn::query()->whereKey($line->id)->toBase()->update(['ip' => $ip]);
                }

                $last = $line->id;
            }
        }

        self::dispatch($last);
    }
}
