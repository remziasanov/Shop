<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Who a mailing goes to (ML-14): everyone with consent or one segment.
 */
enum MailingAudience: string
{
    case All = 'all';
    case Segment = 'segment';
}
