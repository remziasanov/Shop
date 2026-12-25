<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MailTemplateKey;
use App\Mail\MarketingMail;
use App\Models\User;
use App\Services\Telegram\TelegramBotSetup;
use App\Services\Telegram\TelegramClient;
use App\Services\Users\PermissionService;
use App\Settings\ReengagementSettings;
use App\Support\AtomicRateLimiter;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;

/**
 * AC-12, TC-10 «Отправить себе пример» and the preview of advertising texts: demonstration goods only, no outbox row,
 * no limits of the queue, at most 5 sends an hour.
 */
final class MarketingSample
{
    public const PER_HOUR = 5;

    public function __construct(
        private readonly AdContentFactory $content,
        private readonly TelegramMarketingMessage $telegram,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @param  array<string, mixed>|null  $draft  unsaved texts
     */
    public function content(MailTemplateKey $key, ?array $draft = null): MarketingContent
    {
        if (! $key->isAdvertising()) {
            throw new InvalidArgumentException('Not an advertising message.');
        }

        $url = rtrim((string) config('app.url'), '/').'/';
        $chain = str_starts_with($key->value, 'chain_') ? substr($key->value, 6) : null;
        $products = in_array($key, [MailTemplateKey::AbandonedCart, MailTemplateKey::ChainRepeat], true)
            ? [['name' => __('mail_templates.demo.product').' × 1', 'url' => $url, 'image' => null, 'price' => Money::format(99000)]]
            : [];
        $promo = ['code' => 'DEMO-2345', 'discount' => '5%', 'until' => now()->addDays(7)->format('d.m.Y')];

        return $this->content->make(
            $key,
            ['customer_name' => __('mail_templates.demo.name'), 'order_number' => 'D-000001', 'days_since_order' => '90'],
            $chain === null ? __('mail_templates.cart.button') : __('mail_templates.chains.'.$chain.'.button'),
            $url,
            $chain === null ? __('mail_templates.cart.telegram_button') : __('mail_templates.chains.'.$chain.'.telegram_button'),
            $url,
            $products,
            $promo,
            $key === MailTemplateKey::AbandonedCart ? __('mail_templates.cart.price_note') : null,
            $draft,
        );
    }

    public function mail(MailTemplateKey $key, ?array $draft = null): MarketingMail
    {
        return new MarketingMail($this->content($key, $draft), url('/'), app(ReengagementSettings::class)->ad_label);
    }

    /**
     * @param  array<string, mixed>|null  $draft
     * @return bool whether the Telegram message went as well
     *
     * @throws AuthorizationException no right, or more than 5 samples an hour
     */
    public function send(User $actor, MailTemplateKey $key, ?array $draft = null): bool
    {
        if (! $this->permissions->allows($actor, 'settings.reengagement.update')) {
            throw new AuthorizationException;
        }

        if (AtomicRateLimiter::hit('marketing-sample:'.$actor->id, 3600) > self::PER_HOUR) {
            throw new AuthorizationException(__('mail_templates.sample.limit'));
        }

        $content = $this->content($key, $draft);
        Mail::mailer(app(MarketingMailer::class)->name())->to($actor->email)
            ->send(new MarketingMail($content, url('/'), app(ReengagementSettings::class)->ad_label));

        $account = $actor->telegramAccount;

        if ($account === null || $account->chat_started_at === null || ! app(TelegramBotSetup::class)->isConnected()) {
            return false;
        }

        app(TelegramClient::class)->sendMessage((string) $account->telegram_user_id, $this->telegram->text($content), [
            'reply_markup' => $this->telegram->markup($content),
        ]);

        return true;
    }
}
