<?php

declare(strict_types=1);

namespace App\Settings;

use App\Enums\CompanyGroupSource;
use App\Enums\CompanyPointsMode;
use App\Enums\ContractPriceMode;
use App\Enums\CreditDueFrom;
use App\Services\B2b\B2bSettingsWriter;
use Spatie\LaravelSettings\Settings;

/**
 * «Настройки → B2B» (stage 36, TZ 46.10): contract prices, companies, deferred payment and quick order. Every function is
 * off after an update (NF-173). Saved through {@see B2bSettingsWriter}.
 */
class B2bSettings extends Settings
{
    // CP-01.
    public bool $contract_prices_enabled;

    // CP-03.
    public ContractPriceMode $contract_price_mode;

    // CP-07: 0 = no reminder.
    public int $contract_expiry_notice_days;

    // CO-01.
    public bool $companies_enabled;

    // CO-01.
    public bool $companies_seen;

    // CO-02.
    public int $companies_per_customer;

    // CO-02.
    public int $company_members_max;

    // CO-06.
    public CompanyGroupSource $company_group_source;

    // CO-05.
    public CompanyPointsMode $company_points;

    // CO-07.
    public bool $company_invites_need_approval;

    // CO-07: for the whole shop.
    public int $company_invites_per_day;

    // CO-08: the limit of a buyer also refuses orders staff place for the company.
    public bool $company_order_limit_manual;

    // CR-01.
    public bool $credit_enabled;

    // CR-05.
    public CreditDueFrom $credit_due_from;

    // CR-04: works while deferred payment is on.
    public bool $credit_block_overdue;

    // CR-06.
    public bool $credit_reminders;

    // CR-06.
    public int $credit_remind_before_days;

    // CR-06.
    public bool $credit_staff_digest;

    // QO-01.
    public bool $quick_order_enabled;

    // QO-01.
    public bool $quick_order_seen;

    /**
     * QO-01: customer group ids; empty = every signed-in customer.
     *
     * @var list<int>
     */
    public array $quick_order_groups;

    // QO-01.
    public bool $quick_order_guests;

    // QO-01.
    public bool $quick_order_in_header;

    // QO-02.
    public int $quick_order_max_lines;

    // QO-03.
    public int $quick_order_file_rows;

    // QO-05.
    public int $quick_order_cart_lines;

    public static function group(): string
    {
        return 'b2b';
    }
}
