<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\AuditAction;
use App\Mail\MarketingTestMail;
use App\Models\User;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use App\Settings\GeneralSettings;
use App\Settings\ReengagementSettings;
use App\Support\AtomicRateLimiter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Support\Facades\Mail;

/**
 * ML-08: the mail box of advertising letters. `MAIL_MARKETING_*` set up a separate one; without MAIL_MARKETING_HOST
 * the main mailer is used. Passwords stay in `.env` and are never shown.
 */
final class MarketingMailer
{
    public const TESTS_PER_HOUR = 5;

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    public function isSeparate(): bool
    {
        return filled(config('mail.mailers.marketing.host'));
    }

    public function name(): string
    {
        return $this->isSeparate() ? 'marketing' : (string) config('mail.default');
    }

    /** The sender of the separate box; null keeps the global one. */
    public function from(): ?Address
    {
        $address = (string) config('mail.mailers.marketing.from.address');

        if (! $this->isSeparate() || $address === '') {
            return null;
        }

        return new Address($address, (string) (config('mail.mailers.marketing.from.name') ?: config('mail.from.name')));
    }

    /** «Адрес для ответов»; empty = the shop address. */
    public function replyTo(): ?string
    {
        $address = trim(app(ReengagementSettings::class)->reply_to) ?: trim((string) app(GeneralSettings::class)->email);

        return filter_var($address, FILTER_VALIDATE_EMAIL) !== false ? $address : null;
    }

    /**
     * @return array{host: string, from: string}
     */
    public function describe(): array
    {
        $mailer = $this->isSeparate() ? 'marketing' : (string) config('mail.default');

        return [
            'host' => (string) config("mail.mailers.{$mailer}.host", $mailer),
            'from' => $this->from()->address ?? (string) config('mail.from.address'),
        ];
    }

    /**
     * «Отправить тест»: a letter to the staff member's own address through the marketing box.
     *
     * @throws AuthorizationException no right, or more than 5 tests an hour
     */
    public function sendTest(User $actor): void
    {
        if (! $this->permissions->allows($actor, 'settings.reengagement.update')) {
            throw new AuthorizationException;
        }

        if (AtomicRateLimiter::hit('marketing-test:'.$actor->id, 3600) > self::TESTS_PER_HOUR) {
            throw new AuthorizationException(__('reengagement.mailbox.test_limit'));
        }

        Mail::mailer($this->name())->to($actor->email)->send(new MarketingTestMail);
        $this->audit->record(AuditAction::MarketingMailboxTested, $actor);
    }
}
