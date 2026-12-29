<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Concerns\DeliversTelegramMessages;
use App\Mail\AutomationNoticeMail;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\Notifications\TelegramNotifier;
use App\Services\Telegram\Staff\StaffAccess;
use App\Services\Telegram\TelegramClient;
use App\Services\Users\PermissionService;
use App\Services\Users\StaffTwoFactor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * One notice of a rule to one recipient (AR-04). It carries a user id or an address of the shop, never a token and
 * never data of a customer.
 */
class SendAutomationNotice implements ShouldQueue
{
    use DeliversTelegramMessages;
    use Queueable;

    public const CHAT = 'chat';

    public const STAFF = 'staff';

    public const MAIL = 'mail';

    public int $maxExceptions = 3;

    public int $timeout = 30;

    /**
     * @param  string|null  $recipient  e-mail address, staff user id, or null for the work chat
     * @param  list<string>  $lines
     */
    public function __construct(
        public readonly string $channel,
        public readonly ?string $recipient,
        public readonly string $title,
        public readonly string $html,
        public readonly array $lines,
        public readonly ?string $url,
        public readonly bool $aboutOrder,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(TelegramNotifier $telegram, TelegramClient $client): void
    {
        if ($this->channel === self::MAIL) {
            Mail::to((string) $this->recipient)->send(new AutomationNoticeMail($this->title, $this->lines, $this->url));

            return;
        }

        if ($this->channel === self::CHAT) {
            if ($telegram->isEnabled()) {
                $this->deliverTelegram(fn () => $telegram->send($this->html));
            }

            return;
        }

        // Checked again right before sending: the staff member may have lost the rights meanwhile.
        $user = User::query()->find((int) $this->recipient);
        $account = $user === null || ! app(StaffAccess::class)->botReady() ? null : self::account($user, $this->aboutOrder);

        if ($account !== null) {
            $this->deliverTelegram(function () use ($client, $account): void {
                $client->sendMessage((string) $account->telegram_user_id, $this->html);
            });
        }
    }

    /**
     * The chat of a staff member the bot may write to (TS-08, TF-13), null otherwise.
     */
    public static function account(User $user, bool $aboutOrder): ?TelegramAccount
    {
        if (! $user->is_active || ! app(StaffTwoFactor::class)->allowsTelegram($user)
            || ($aboutOrder && ! app(PermissionService::class)->allows($user, 'orders.view'))) {
            return null;
        }

        $account = TelegramAccount::query()->where('user_id', $user->id)->first();

        return $account === null || $account->chat_started_at === null || $account->bot_blocked_at !== null ? null : $account;
    }

    public function failed(Throwable $e): void
    {
        // No recipient and no text (NF-15).
        Log::warning('Automation notice failed', ['channel' => $this->channel, 'exception' => $e::class]);
    }
}
