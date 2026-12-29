<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Filament\Pages\Debts;
use App\Jobs\Concerns\DeliversTelegramMessages;
use App\Mail\CreditDigestMail;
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
 * CR-06: the digest of overdue payments for the shop (no names, no phones): one e-mail or one work chat message.
 */
class SendCreditDigest implements ShouldQueue
{
    use DeliversTelegramMessages;
    use Queueable;

    public const MAIL = 'mail';

    public const TELEGRAM = 'telegram';

    public int $maxExceptions = 3;

    public int $timeout = 30;

    /**
     * @param  array<string, string>  $params  placeholders: `count`, `amount`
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
        $subject = __('b2b.credit.digest.subject', $this->params);
        $body = __('b2b.credit.digest.body', $this->params);

        if ($this->channel === self::TELEGRAM) {
            $this->deliverTelegram(fn () => $telegram->send('<b>'.HtmlEscaper::e($subject).'</b>'."\n".HtmlEscaper::e($body)."\n".HtmlEscaper::e(Debts::getUrl())));

            return;
        }

        if (blank($this->to)) {
            return;
        }

        Mail::to($this->to)->send(new CreditDigestMail($subject, $body, Debts::getUrl()));
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Credit digest failed', [
            'channel' => $this->channel,
            'to' => PiiMask::email($this->to),
            'exception' => $e::class,
            'message' => MailDeliveryException::mask($e->getMessage()),
        ]);
    }
}
