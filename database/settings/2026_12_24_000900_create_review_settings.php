<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-89 (D-234): «Настройки → Отзывы». The main switch, the photos, the phone confirmation of guests and the review
 * reminders are off after an update; the other values act only once reviews are switched on.
 */
return new class extends SettingsMigration
{
    private const VALUES = [
        'enabled' => false,
        'author_mode' => 'buyers',
        'require_phone_verified' => false,
        'guest_phone_enabled' => false,
        'publish_mode' => 'moderated',
        'photos_need_moderation' => true,
        'text_required' => false,
        'photos_enabled' => false,
        'edit_window_minutes' => 60,
        'stop_words' => [],
        'reject_reasons' => [
            'Не относится к товару',
            'Оскорбления или ненормативная лексика',
            'Реклама или ссылки',
            'Личные данные в тексте',
            'Повтор',
        ],
        'photos_first' => false,
        'show_rating_in_listings' => true,
        'json_ld_enabled' => true,
        'json_ld_min_reviews' => 1,
        'notify_shop_mail' => true,
        'notify_shop_telegram' => false,
        'notify_only_pending' => true,
        'notify_author_published' => true,
        'notify_author_rejected' => true,
        'notify_author_reply' => true,
        'requests_enabled' => false,
        'requests_since' => null,
        'request_days' => 7,
        'request_mail' => true,
        'request_telegram' => true,
        'request_consent' => 'opt_in',
        'author_name_format' => 'initial',
        'on_account_deletion' => 'delete',
    ];

    public function up(): void
    {
        foreach (self::VALUES as $name => $value) {
            $this->migrator->add('reviews.'.$name, $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::VALUES) as $name) {
            $this->migrator->delete('reviews.'.$name);
        }
    }
};
