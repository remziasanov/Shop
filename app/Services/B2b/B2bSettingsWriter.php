<?php

declare(strict_types=1);

namespace App\Services\B2b;

use App\Enums\AuditAction;
use App\Enums\CompanyGroupSource;
use App\Enums\CompanyPointsMode;
use App\Enums\ContractPriceMode;
use App\Enums\CreditDueFrom;
use App\Models\CustomerGroup;
use App\Models\User;
use App\Services\Settings\Stage36SettingsWriter;
use App\Settings\B2bSettings;
use App\Settings\OrderDeskSettings;
use Spatie\LaravelSettings\Settings;

/**
 * Saves «Настройки → B2B».
 */
final class B2bSettingsWriter extends Stage36SettingsWriter
{
    public const SWITCHES = ['contract_prices_enabled', 'companies_enabled', 'credit_enabled', 'quick_order_enabled'];

    public const BOOLEANS = ['company_invites_need_approval', 'company_order_limit_manual', 'credit_block_overdue', 'credit_reminders', 'credit_staff_digest', 'quick_order_guests', 'quick_order_in_header'];

    public const NUMBERS = [
        'contract_expiry_notice_days' => [0, 365],
        'companies_per_customer' => [1, 50],
        'company_members_max' => [1, 200],
        'company_invites_per_day' => [1, 10000],
        'credit_remind_before_days' => [1, 60],
        'quick_order_max_lines' => [1, 1000],
        'quick_order_file_rows' => [1, 5000],
        'quick_order_cart_lines' => [1, 1000],
    ];

    protected function permission(): string
    {
        return 'settings.b2b.update';
    }

    protected function action(): AuditAction
    {
        return AuditAction::B2bSettingsChanged;
    }

    protected function settings(): Settings
    {
        return app(B2bSettings::class);
    }

    protected function switches(): array
    {
        return self::SWITCHES;
    }

    protected function booleans(): array
    {
        return [...self::SWITCHES, ...self::BOOLEANS];
    }

    protected function numbers(): array
    {
        return self::NUMBERS;
    }

    protected function enums(): array
    {
        return [
            'contract_price_mode' => ContractPriceMode::class,
            'company_group_source' => CompanyGroupSource::class,
            'company_points' => CompanyPointsMode::class,
            'credit_due_from' => CreditDueFrom::class,
        ];
    }

    protected function lists(): array
    {
        return ['quick_order_groups'];
    }

    protected function marks(): array
    {
        return ['companies_enabled' => 'companies_seen', 'quick_order_enabled' => 'quick_order_seen'];
    }

    protected function check(array $values, Settings $settings): void
    {
        // CR-01: the debt is counted from the payment journal.
        if (($values['credit_enabled'] ?? false) === true && ! app(B2bSettings::class)->credit_enabled && ! app(OrderDeskSettings::class)->payments_enabled) {
            $this->fail('credit_enabled', __('b2b.errors.payments_required'));
        }

        foreach ($values['quick_order_groups'] ?? [] as $id) {
            if (! is_numeric($id) || ! CustomerGroup::query()->whereKey((int) $id)->exists()) {
                $this->fail('quick_order_groups', __('integrations.errors.value'));
            }
        }
    }

    public function save(User $actor, array $data): void
    {
        if (isset($data['quick_order_groups'])) {
            $data['quick_order_groups'] = array_values(array_map(intval(...), array_filter((array) $data['quick_order_groups'], is_numeric(...))));
        }

        parent::save($actor, $data);
    }
}
