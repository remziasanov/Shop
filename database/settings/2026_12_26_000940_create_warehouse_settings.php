<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * NF-106 (D-234, D-285): «Настройки → Склад и возвраты». All five main switches are off after an update; the other
 * values act only once a feature is switched on. The stock journal itself is written regardless (D-274).
 */
return new class extends SettingsMigration
{
    private const VALUES = [
        'journal_enabled' => false,
        'journal_retention_months' => 24,
        'adjustment_reasons' => ['Пересчёт', 'Брак', 'Потеря', 'Пересортица', 'Другое'],
        'receiving_enabled' => false,
        'receiving_update_costs' => false,
        'receiving_cost_mode' => 'last',
        'stocktaking_enabled' => false,
        'stocktaking_include_open_orders' => true,
        'low_stock_enabled' => false,
        'low_stock_storefront' => false,
        'low_stock_digest_mail' => false,
        'low_stock_digest_telegram' => false,
        'low_stock_recipients' => [],
        'low_stock_hour' => 9,
        'low_stock_weekdays' => [1, 2, 3, 4, 5, 6, 7],
        'low_stock_skip_empty' => true,
        'low_stock_digest_sent_on' => null,
        'returns_enabled' => false,
        'returns_warn_days' => 0,
        'returns_dispositions' => [
            'not_suitable' => 'restock',
            'defect' => 'write_off',
            'wrong_item' => 'restock',
            'damaged' => 'write_off',
            'other' => 'restock',
        ],
        'returns_release_promo' => false,
        'returns_notify_customer' => false,
        'returns_money_text' => 'Деньги вернём тем же способом, которым была оплата, в согласованный с вами срок.',
        'returns_show_in_cabinet' => false,
        'returns_statement_intro' => 'Прошу принять возвращаемый товар и вернуть мне денежные средства.',
        'returns_statement_footer' => 'Товар передан продавцу. Претензий по приёму товара нет.',
        'returns_used_at' => null,
    ];

    public function up(): void
    {
        foreach (self::VALUES as $name => $value) {
            $this->migrator->add('warehouse.'.$name, $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::VALUES) as $name) {
            $this->migrator->delete('warehouse.'.$name);
        }
    }
};
