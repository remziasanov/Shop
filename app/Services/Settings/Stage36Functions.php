<?php

declare(strict_types=1);

namespace App\Services\Settings;

/**
 * The single list of the stage 36 function switches that can be turned on (NF-173): a function whose part is not merged
 * yet keeps its switch disabled with an explanation. The part that ships a function adds its setting name here.
 */
final class Stage36Functions
{
    /** @var list<string> */
    private const AVAILABLE = ['webhooks_enabled', 'api_enabled', 'exchange_enabled', 'exchange_import_enabled', 'exchange_orders_enabled', 'tags_enabled', 'automation_enabled', 'contract_prices_enabled', 'quick_order_enabled', 'companies_enabled', 'credit_enabled'];

    /** @var list<string>|null */
    private ?array $overridden = null;

    public function isAvailable(string $setting): bool
    {
        return in_array($setting, $this->overridden ?? self::AVAILABLE, true);
    }

    /**
     * For tests of the parts that are not merged yet.
     *
     * @param  list<string>  $settings
     */
    public function makeAvailable(array $settings): void
    {
        $this->overridden = $settings;
    }
}
