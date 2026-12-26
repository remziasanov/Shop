<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * GC-05: why a certificate was issued (liabilities report, 44.11).
 */
enum CertificateBasis: string
{
    case Gift = 'gift';
    case Compensation = 'compensation';
    case PaidOffline = 'paid_offline';
    case Other = 'other';

    public function label(): string
    {
        return __('certificates.basis.'.$this->value);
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
