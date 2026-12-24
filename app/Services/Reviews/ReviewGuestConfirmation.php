<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\PhoneVerificationPurpose;
use App\Enums\VerificationPurpose;
use App\Exceptions\CustomerAuthException;
use App\Exceptions\CustomerThrottledException;
use App\Exceptions\PhoneVerificationException;
use App\Exceptions\ReviewException;
use App\Models\Customer;
use App\Models\Product;
use App\Services\Customers\EmailNormalizer;
use App\Services\Customers\VerificationCodeService;
use App\Services\PhoneVerification\PhoneVerificationService;
use App\Settings\ReviewSettings;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * RV-05: a guest confirms an e-mail (the codes of section 17) or, when allowed, a phone (section 33) before the review
 * is saved. Until then the text waits in the session, not in the database. A confirmation works for 30 minutes in this
 * session and for one review. No photos travel before it: they are attached on the code page.
 *
 * @phpstan-type Draft array{product_id: int, name: string, channel: 'email'|'phone', contact: string, rating: int, body: string|null, binding: string, verified_until: int|null}
 */
final class ReviewGuestConfirmation
{
    public const KEY = 'review_guest_draft';

    public const VALID_SECONDS = 1800;

    public function __construct(
        private readonly ReviewSettings $settings,
        private readonly VerificationCodeService $codes,
        private readonly PhoneVerificationService $phones,
    ) {}

    public function phoneAllowed(): bool
    {
        return $this->settings->guest_phone_enabled && $this->phones->isEnabled();
    }

    /**
     * Keeps the draft and sends the code.
     *
     * @throws ReviewException
     */
    public function start(Session $session, Product $product, string $name, ?string $email, ?string $phone, ReviewData $data, string $ip): void
    {
        $channel = 'email';
        $contact = null;

        if (filled($email)) {
            $contact = EmailNormalizer::normalize($email);

            if ($contact === null) {
                throw new ReviewException(__('reviews.errors.email'));
            }
        } elseif ($this->phoneAllowed() && filled($phone)) {
            $channel = 'phone';
            $contact = PhoneVerificationService::canonical((string) $phone);
        }

        if ($contact === null) {
            throw new ReviewException(__('reviews.errors.contact'));
        }

        $this->assertNotBarred($channel, $contact);

        $draft = [
            'product_id' => $product->id,
            'name' => $name,
            'channel' => $channel,
            'contact' => $contact,
            'rating' => $data->rating,
            'body' => ReviewText::clean($data->body),
            'binding' => Str::random(40),
            'verified_until' => null,
        ];

        $previous = $this->draft($session, $product);

        if ($previous !== null && $previous['contact'] === $contact) {
            $draft['binding'] = $previous['binding'];
        }

        $session->put(self::KEY, $draft);
        $this->send($session, $draft, $ip);
    }

    /**
     * @return Draft|null the waiting draft of this product
     */
    public function draft(Session $session, Product $product): ?array
    {
        /** @var Draft|null $draft */
        $draft = $session->get(self::KEY);

        return $draft !== null && $draft['product_id'] === $product->id ? $draft : null;
    }

    /** @param  Draft  $draft */
    public function isVerified(array $draft): bool
    {
        return $draft['verified_until'] !== null && $draft['verified_until'] > now()->getTimestamp();
    }

    /**
     * @param  Draft  $draft
     *
     * @throws ReviewException
     */
    public function resend(Session $session, array $draft, string $ip): void
    {
        $this->send($session, $draft, $ip);
    }

    /**
     * Checks the code; the draft stays verified for 30 minutes.
     *
     * @param  Draft  $draft
     * @return Draft
     *
     * @throws ReviewException
     */
    public function verify(Session $session, array $draft, string $code, string $ip): array
    {
        if (! $this->isVerified($draft)) {
            try {
                $draft['channel'] === 'email'
                    ? $this->codes->verify(VerificationPurpose::Review, $draft['contact'], $code, $ip, $draft['binding'])
                    : $this->phones->verify($draft['contact'], PhoneVerificationPurpose::Review, $code, $session, $ip);
            } catch (CustomerThrottledException $e) {
                throw new ReviewException($e->getMessage(), 429);
            } catch (CustomerAuthException|PhoneVerificationException $e) {
                throw new ReviewException($e->getMessage());
            }

            $draft['verified_until'] = now()->getTimestamp() + self::VALID_SECONDS;
            $session->put(self::KEY, $draft);
        }

        return $draft;
    }

    /** The confirmation was used by a review. */
    public function forget(Session $session): void
    {
        $draft = $session->get(self::KEY);
        $session->forget(self::KEY);

        if (is_array($draft) && ($draft['channel'] ?? null) === 'phone') {
            $this->phones->forget(PhoneVerificationPurpose::Review, $session);
        }
    }

    /**
     * @param  Draft  $draft
     */
    private function send(Session $session, array $draft, string $ip): void
    {
        try {
            if ($draft['channel'] === 'email') {
                $this->codes->request(VerificationPurpose::Review, $draft['contact'], $ip, binding: $draft['binding']);

                return;
            }

            if ($this->phones->start($draft['contact'], PhoneVerificationPurpose::Review, $session, $ip)->skipped) {
                // PV-05: without a confirmed number there is no review.
                throw new ReviewException(__('reviews.errors.phone_unavailable'));
            }
        } catch (CustomerThrottledException $e) {
            throw new ReviewException($e->getMessage(), 429);
        } catch (PhoneVerificationException $e) {
            throw new ReviewException($e->getMessage());
        } catch (CustomerAuthException $e) {
            throw new ReviewException($e->getMessage());
        }
    }

    /** RV-02: a blocked or anonymized account does not write as a guest either. */
    private function assertNotBarred(string $channel, string $contact): void
    {
        $barred = $channel === 'email' && Customer::query()->where('email', $contact)
            ->where(fn ($query) => $query->where('is_blocked', true)->orWhereNotNull('anonymized_at'))->exists();

        if ($barred) {
            throw new ReviewException(__('reviews.errors.not_allowed'), 403);
        }
    }
}
