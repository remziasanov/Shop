<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\StaffSecurityNotice;
use App\Mail\StaffSecurityNoticeMail;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\Telegram\Staff\StaffAccess;
use App\Services\Telegram\TelegramClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * One service message to a staff member about their own account (TF-16, LJ-09). Carries an id and words only.
 */
class SendStaffSecurityNotice implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    /**
     * @param  array<string, string|null>  $details
     */
    public function __construct(public readonly int $userId, public readonly StaffSecurityNotice $notice, public readonly array $details) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(StaffAccess $access, TelegramClient $client): void
    {
        $user = User::query()->find($this->userId);

        if ($user === null) {
            return;
        }

        $mail = new StaffSecurityNoticeMail($this->notice, $this->details);
        Mail::to($user->email)->send($mail);

        // LJ-09: a new device is also announced in Telegram, under the rules of the personal notifications (TS-08); wrong
        // codes (TF-05) go to any linked Telegram.
        $wanted = $this->notice === StaffSecurityNotice::CodeGuessing
            || ($this->notice === StaffSecurityNotice::NewDevice && $user->telegram_personal_notify);

        if (! $wanted || ! $access->botReady()) {
            return;
        }

        try {
            $account = TelegramAccount::query()->where('user_id', $user->id)->first();

            if ($account !== null && $account->chat_started_at !== null && $account->bot_blocked_at === null) {
                $client->sendMessage((string) $account->telegram_user_id, $mail->plainText());
            }
        } catch (Throwable $e) {
            // The e-mail is sent: a retry of the whole job would repeat it.
            Log::warning('Staff security Telegram message failed.', ['user_id' => $this->userId, 'exception' => $e::class]);
        }
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Staff security notice failed.', ['user_id' => $this->userId, 'notice' => $this->notice->value, 'exception' => $e::class]);
    }
}
