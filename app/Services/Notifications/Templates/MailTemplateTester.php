<?php

declare(strict_types=1);

namespace App\Services\Notifications\Templates;

use App\Enums\MailTemplateKey;
use App\Models\User;
use App\Support\AtomicRateLimiter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Mail;

/**
 * ET-07 «Отправить себе»: the unsaved texts with demonstration data to the staff member's own address, 10 an hour.
 */
final class MailTemplateTester
{
    public const PER_HOUR = 10;

    public function __construct(
        private readonly MailTemplateSaver $saver,
        private readonly MailTemplateDemo $demo,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function send(User $actor, MailTemplateKey $key, array $data): void
    {
        if (! $this->saver->may($actor, $key, 'update')) {
            throw new AuthorizationException;
        }

        if (AtomicRateLimiter::hit('mail-template-test:'.$actor->id, 3600) > self::PER_HOUR) {
            throw new AuthorizationException(__('mail_templates.sample.limit_templates'));
        }

        // `sendNow`: the queued mail classes must not go through the queue with invented models.
        Mail::to($actor->email)->sendNow($this->demo->mailable($key, $this->saver->validate($key, $data)));
    }
}
