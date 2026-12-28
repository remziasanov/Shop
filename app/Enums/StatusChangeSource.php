<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a status change or an audited action came from (TS-03, TS-07): the admin panel, Telegram, the customer or the system. The audit log only uses `admin` and `telegram`.
 */
enum StatusChangeSource: string
{
    case Admin = 'admin';
    case Telegram = 'telegram';
    case Customer = 'customer';
    case System = 'system';
    /** TK-07: the status was moved by the tracking of a delivery service. */
    case Delivery = 'delivery';
    /** API-07 (stage 36): a change made with an API token. */
    case Api = 'api';
    /** IX-10 (stage 36): the automatic exchange. */
    case Exchange = 'exchange';
    /** AR-06 (stage 36): an automation rule. */
    case Automation = 'automation';

    /**
     * Stage 36: values no code writes yet. The part of the stage that starts writing a value removes it here, so the
     * filters of the admin look as before until then (NF-173).
     */
    private const NOT_WRITTEN_YET = [self::Api, self::Exchange, self::Automation];

    public function label(): string
    {
        return __('telegram.change_source.'.$this->value);
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            if (! in_array($case, self::NOT_WRITTEN_YET, true)) {
                $options[$case->value] = $case->label();
            }
        }

        return $options;
    }
}
