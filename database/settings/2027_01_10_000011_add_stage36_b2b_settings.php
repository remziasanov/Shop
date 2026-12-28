<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-173 (D-234): the defaults of «Настройки → B2B» (TZ 46.10). Every function is off after an update.
 */
return new class extends SettingsMigration
{
    private const VALUES = [
        'contract_prices_enabled' => false,
        'contract_price_mode' => 'fixed',
        'contract_expiry_notice_days' => 14,
        'companies_enabled' => false,
        'companies_seen' => false,
        'companies_per_customer' => 5,
        'company_members_max' => 20,
        'company_group_source' => 'owner',
        'company_points' => 'buyer',
        'company_invites_need_approval' => false,
        'company_invites_per_day' => 100,
        'credit_enabled' => false,
        'credit_due_from' => 'completed',
        'credit_block_overdue' => true,
        'credit_reminders' => false,
        'credit_remind_before_days' => 3,
        'credit_staff_digest' => false,
        'quick_order_enabled' => false,
        'quick_order_seen' => false,
        'quick_order_groups' => [],
        'quick_order_guests' => false,
        'quick_order_in_header' => false,
        'quick_order_max_lines' => 200,
        'quick_order_file_rows' => 500,
        'quick_order_cart_lines' => 200,
    ];

    public function up(): void
    {
        foreach (self::VALUES as $name => $value) {
            $this->migrator->add('b2b.'.$name, $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::VALUES) as $name) {
            $this->migrator->deleteIfExists('b2b.'.$name);
        }
    }
};
