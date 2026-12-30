<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

require_once __DIR__.'/Support/off_state.php';
require_once __DIR__.'/Support/sales.php';
require_once __DIR__.'/Support/storefront_sales.php';
require_once __DIR__.'/Support/seo.php';
require_once __DIR__.'/Support/roles.php';
require_once __DIR__.'/Support/age.php';
require_once __DIR__.'/Support/groups.php';
require_once __DIR__.'/Support/feeds.php';
require_once __DIR__.'/Support/customers.php';
require_once __DIR__.'/Support/companies.php';
require_once __DIR__.'/Support/credit.php';
require_once __DIR__.'/Support/attributes.php';
require_once __DIR__.'/Support/facets.php';
require_once __DIR__.'/Support/variants.php';
require_once __DIR__.'/Support/group_prices.php';
require_once __DIR__.'/Support/promo.php';
require_once __DIR__.'/Support/reservation_cart.php';
require_once __DIR__.'/Support/pdf.php';
require_once __DIR__.'/Support/telegram.php';
require_once __DIR__.'/Support/phone_verification.php';
require_once __DIR__.'/Support/notifications.php';
require_once __DIR__.'/Support/pwa.php';
require_once __DIR__.'/Support/price_calculator.php';
require_once __DIR__.'/Support/analytics.php';
require_once __DIR__.'/Support/manual_order.php';
require_once __DIR__.'/Support/reports.php';
require_once __DIR__.'/Support/discounts.php';
require_once __DIR__.'/Support/collections.php';
require_once __DIR__.'/Support/stock_journal.php';
require_once __DIR__.'/Support/warehouse.php';
require_once __DIR__.'/Support/returns.php';
require_once __DIR__.'/Support/stocktaking.php';
require_once __DIR__.'/Support/marketing.php';
require_once __DIR__.'/Support/delivery.php';
require_once __DIR__.'/Support/shipments.php';
require_once __DIR__.'/Support/bundles.php';
require_once __DIR__.'/Support/certificates.php';
require_once __DIR__.'/Support/loyalty.php';
require_once __DIR__.'/Support/referrals.php';
require_once __DIR__.'/Support/together.php';
require_once __DIR__.'/Support/webhooks.php';
require_once __DIR__.'/Support/api.php';
require_once __DIR__.'/Support/exchange.php';
require_once __DIR__.'/Support/automation.php';
require_once __DIR__.'/Support/contracts.php';
require_once __DIR__.'/Support/quick_order.php';
require_once __DIR__.'/Support/migrations.php';

// CI runs the suites without a Vite build: storefront pages must not need public/build in tests.
pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function (): void {
        $this->withoutVite();
    })
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Unit');
