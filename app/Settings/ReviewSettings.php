<?php

declare(strict_types=1);

namespace App\Settings;

use App\Enums\ReviewAuthorMode;
use App\Enums\ReviewNameFormat;
use App\Enums\ReviewOnAccountDeletion;
use App\Enums\ReviewPublishMode;
use App\Enums\ReviewRequestConsent;
use Spatie\LaravelSettings\Settings;

/**
 * «Настройки → Отзывы» (NF-89, D-234). Off after an update; while `enabled` is false nothing else here acts.
 */
class ReviewSettings extends Settings
{
    /** RV-01: reviews of products. */
    public bool $enabled;

    // RV-02. A doc block without `@var` would switch off the enum cast, so the enum properties have line comments.
    public ReviewAuthorMode $author_mode;

    /** RV-02: a signed-in customer needs a confirmed phone. */
    public bool $require_phone_verified;

    /** RV-05: a guest may confirm a phone instead of an e-mail (each confirmation costs money, section 33). */
    public bool $guest_phone_enabled;

    // RV-10.
    public ReviewPublishMode $publish_mode;

    /** RV-10: with instant publication, reviews with photos still wait for moderation. */
    public bool $photos_need_moderation;

    /** RV-06: the text is required (at least 10 characters). */
    public bool $text_required;

    /** RV-07. */
    public bool $photos_enabled;

    /** RV-09: minutes an author may edit a review, 0 = not allowed, at most 1440. */
    public int $edit_window_minutes;

    /**
     * RV-11: one word per row, at most 200.
     *
     * @var list<string>
     */
    public array $stop_words;

    /**
     * RV-13: the reasons a moderator picks from.
     *
     * @var list<string>
     */
    public array $reject_reasons;

    /** RV-18: reviews with photos and text first in the default order. */
    public bool $photos_first;

    /** RV-19. */
    public bool $show_rating_in_listings;

    /** RV-20. */
    public bool $json_ld_enabled;

    /** RV-20: published reviews needed before the rating is marked up. */
    public int $json_ld_min_reviews;

    /** RV-24. */
    public bool $notify_shop_mail;

    public bool $notify_shop_telegram;

    /** RV-24: no notification about reviews published at once. */
    public bool $notify_only_pending;

    /** RV-25. */
    public bool $notify_author_published;

    public bool $notify_author_rejected;

    public bool $notify_author_reply;

    /** RV-26: ask to rate a purchase. */
    public bool $requests_enabled;

    /**
     * RV-26: when the reminders were switched on (ISO 8601); only requests completed later are reminded about. Written
     * by the settings page, not a form field.
     */
    public ?string $requests_since;

    /** RV-26: days after completion, 1–60. */
    public int $request_days;

    public bool $request_mail;

    public bool $request_telegram;

    // RV-27.
    public ReviewRequestConsent $request_consent;

    // RV-29.
    public ReviewNameFormat $author_name_format;

    // RV-29.
    public ReviewOnAccountDeletion $on_account_deletion;

    public static function group(): string
    {
        return 'reviews';
    }
}
