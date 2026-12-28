<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Jobs\Concerns\DeliversTelegramMessages;
use App\Mail\WebhookDisabledMail;
use App\Services\Notifications\HtmlEscaper;
use App\Services\Notifications\MailDeliveryException;
use App\Services\Notifications\TelegramNotifier;
use App\Support\PiiMask;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * WH-08: one notice to the shop about a switched off webhook address: one e-mail or one work chat message.
 */
class SendWebhookAlert implements ShouldQueue
{
    use DeliversTelegramMessages;
    use Queueable;

    public const MAIL = 'mail';

    public const TELEGRAM = 'telegram';

    public int $maxExceptions = 3;

    public int $timeout = 30;

    /**
     * @param  array<string, string>  $params  placeholders: `name`, `host`, `reason`, `error`
     */
    public function __construct(
        public readonly string $channel,
        public readonly ?string $to,
        public readonly array $params,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(TelegramNotifier $telegram): void
    {
        $subject = __('integrations.webhooks.alert.subject', $this->params);
        $body = __('integrations.webhooks.alert.body', $this->params);

        if ($this->channel === self::TELEGRAM) {
            $this->deliverTelegram(fn () => $telegram->send('<b>'.HtmlEscaper::e($subject).'</b>'."\n".HtmlEscaper::e($body)));

            return;
        }

        if (blank($this->to)) {
            return;
        }

        Mail::to($this->to)->send(new WebhookDisabledMail($subject, $body));
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Webhook notice failed', [
            'channel' => $this->channel,
            'to' => PiiMask::email($this->to),
            'exception' => $e::class,
            'message' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
