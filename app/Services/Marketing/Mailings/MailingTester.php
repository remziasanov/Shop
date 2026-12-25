<?php

declare(strict_types=1);

namespace App\Services\Marketing\Mailings;

use App\Enums\AuditAction;
use App\Enums\MailingPromoMode;
use App\Enums\MailingStatus;
use App\Enums\MarketingChannel;
use App\Exceptions\MailingException;
use App\Mail\MarketingMail;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Mailing;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Marketing\MarketingContent;
use App\Services\Marketing\MarketingMailer;
use App\Services\Marketing\PromoDescription;
use App\Services\Marketing\TelegramMarketingMessage;
use App\Services\Telegram\TelegramBotSetup;
use App\Services\Telegram\TelegramClient;
use App\Services\Users\AuditLogger;
use App\Settings\ReengagementSettings;
use App\Support\AtomicRateLimiter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * ML-20: the test send to the staff member themselves and the preview of the form: a demonstration customer and code,
 * direct links without counting, no outbox row and no queue limits.
 */
final class MailingTester
{
    public const PER_HOUR = 10;

    public function __construct(
        private readonly MailingService $mailings,
        private readonly MailingSaver $saver,
        private readonly MailingRenderer $renderer,
        private readonly TelegramMarketingMessage $telegram,
        private readonly MarketingMailer $mailer,
        private readonly AuditLogger $audit,
    ) {}

    public function content(Mailing $mailing, MarketingChannel $channel, string $subjectPrefix = ''): MarketingContent
    {
        $customer = new Customer(['name' => __('mailings.demo.name')]);
        $customer->customer_group_id = CustomerGroup::retail()->id;
        $promo = null;

        if ($mailing->promo_mode === MailingPromoMode::Shared) {
            $code = $mailing->promo_code_id === null ? null : PromoCode::query()->find($mailing->promo_code_id);
            $promo = $code === null ? null : PromoDescription::of($code);
        } elseif ($mailing->promo_mode === MailingPromoMode::Personal) {
            $params = $mailing->promo_params ?? [];
            $promo = ['code' => 'DEMO-2345', 'discount' => __('mailings.demo.discount'), 'until' => now()->addDays((int) ($params['days'] ?? 14))->format('d.m.Y')];
        }

        return $this->renderer->content($mailing, $customer, $channel, $promo, [], $subjectPrefix);
    }

    /** The letter as it is rendered, for the preview. */
    public function mail(Mailing $mailing, string $subjectPrefix = ''): MarketingMail
    {
        return new MarketingMail($this->content($mailing, MarketingChannel::Email, $subjectPrefix), url('/'), app(ReengagementSettings::class)->ad_label);
    }

    /** The Telegram text as it is sent. */
    public function telegramText(Mailing $mailing): string
    {
        return $this->telegram->text($this->content($mailing, MarketingChannel::Telegram));
    }

    /**
     * @return array{email: bool, telegram: bool} what was sent
     *
     * @throws AuthorizationException no right, or more than 10 tests an hour
     * @throws MailingException the mailing is not ready or there is nowhere to send
     */
    public function send(User $actor, Mailing $mailing): array
    {
        if (! $this->mailings->allows($actor, 'mailings.update')) {
            throw new AuthorizationException;
        }

        $mailing = Mailing::query()->findOrFail($mailing->id);

        if ($mailing->status !== MailingStatus::Draft) {
            throw new MailingException(__('mailings.errors.not_draft'));
        }

        $problems = $this->saver->problems($mailing, complete: true);

        if ($problems !== []) {
            throw new MailingException(implode(' ', $problems));
        }

        $account = $actor->telegramAccount;
        $byTelegram = in_array(MarketingChannel::Telegram->value, $mailing->channels, true)
            && $account !== null && $account->chat_started_at !== null && app(TelegramBotSetup::class)->isConnected();
        $byEmail = in_array(MarketingChannel::Email->value, $mailing->channels, true);

        if (! $byEmail && ! $byTelegram) {
            throw new MailingException(__('mailings.errors.no_test_channel'));
        }

        if (AtomicRateLimiter::hit('mailing-test:'.$actor->id, 3600) > self::PER_HOUR) {
            throw new AuthorizationException(__('mailings.errors.test_limit', ['max' => self::PER_HOUR]));
        }

        if ($byEmail) {
            Mail::mailer($this->mailer->name())->to($actor->email)->send($this->mail($mailing, __('mailings.test_prefix')));
        }

        if ($byTelegram) {
            $content = $this->content($mailing, MarketingChannel::Telegram);
            app(TelegramClient::class)->sendMessage((string) $account->telegram_user_id, e(__('mailings.test_prefix'))."\n".$this->telegram->text($content), [
                'reply_markup' => $this->telegram->markup($content),
            ]);
        }

        // Only the content that was sent counts as tested: an edit saved meanwhile has a newer version (ML-20).
        // Compared under the row lock, not by the count of changed rows: MySQL counts none for a repeat in one second.
        DB::transaction(function () use ($mailing): void {
            $current = Mailing::query()->whereKey($mailing->id)->lockForUpdate()->first();

            if ($current === null || $current->version !== $mailing->version) {
                throw new MailingException(__('mailings.errors.conflict'));
            }

            $current->forceFill(['test_sent_at' => now()])->save();
        });

        $this->audit->record(AuditAction::MailingTestSent, $actor, $mailing, ['code' => $mailing->code, 'recipients' => 1]);

        return ['email' => $byEmail, 'telegram' => $byTelegram];
    }
}
