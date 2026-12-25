<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * State of a mailing (ML-14).
 */
enum MailingStatus: string
{
    case Draft = 'draft';
    case Preparing = 'preparing';
    case Sending = 'sending';
    case Paused = 'paused';
    case Sent = 'sent';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __('reengagement.mailing_statuses.'.$this->value);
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
