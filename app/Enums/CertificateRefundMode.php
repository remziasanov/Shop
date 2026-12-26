<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * GC-22: how a return splits its amount between the certificate and money.
 */
enum CertificateRefundMode: string
{
    case Proportional = 'proportional';
    case CertificateFirst = 'certificate_first';
    case MoneyFirst = 'money_first';

    public function label(): string
    {
        return __('certificates.refund_mode.'.$this->value);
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
