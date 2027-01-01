<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Page;
use App\Models\Product;
use App\Services\Content\DefaultPageTemplates;
use App\Services\Help\SetupChecklist;
use App\Services\System\Heartbeat;
use App\Settings\GeneralSettings;
use App\Settings\HelpSettings;
use App\Settings\LegalSettings;
use App\Settings\NotificationSettings;

function notificationsTo(array $emails): void
{
    $settings = app(NotificationSettings::class);
    $settings->notify_emails = $emails;
    $settings->save();
}

/** Everything the checklist asks for, done. */
function completeShop(): void
{
    notificationsTo(['shop@example.test']);

    $general = app(GeneralSettings::class);
    $general->shop_name = 'Лавка';
    $general->email = 'shop@example.test';
    $general->save();

    $legal = app(LegalSettings::class);
    $legal->seller_details = 'ИП Тестовый';
    $legal->save();

    Page::query()->whereIn('slug', [...SetupChecklist::INFO_PAGE_SLUGS, DefaultPageTemplates::PRIVACY_SLUG, DefaultPageTemplates::CONSENT_SLUG])
        ->update(['content' => '<p>Наш текст</p>', 'is_active' => true]);

    Category::factory()->create();
    Product::factory()->create();

    $help = app(HelpSettings::class);
    $help->checklist_checked = ['delivery_methods', 'payment_methods'];
    $help->save();

    app(Heartbeat::class)->touch();
}
