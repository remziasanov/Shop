<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * GC-04: kind of a certificate ledger row.
 */
enum CertificateOperation: string
{
    case Issue = 'issue';
    case Redeem = 'redeem';
    case Restore = 'restore';
    case Refund = 'refund';
    case Adjust = 'adjust';
    case Expire = 'expire';
    case Extend = 'extend';
    case Voided = 'void';

    public function label(): string
    {
        return __('certificates.operation.'.$this->value);
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
