<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

class GeneralSettings extends Settings
{
    public string $shop_name;

    public ?string $tagline;

    /** Public disk path, e.g. settings/logo.png. */
    public ?string $logo;

    /** Public disk path. */
    public ?string $favicon;

    /** @var array<int, string> */
    public array $phones;

    public ?string $email;

    public ?string $address;

    public ?string $working_hours;

    /**
     * Items: title, url.
     */
    public array $social_links;

    public ?string $footer_text;

    // QO-01: a copy of B2bSettings::$quick_order_enabled, kept by AppServiceProvider (NF-176).
    public bool $quick_order_storefront;

    /** CR-01, NF-176: a copy of `b2b.credit_enabled` for the storefront. */
    public bool $credit_storefront;

    public bool $shop_open;

    public ?string $closed_message;

    public static function group(): string
    {
        return 'general';
    }
}
