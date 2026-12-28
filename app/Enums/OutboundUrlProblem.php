<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why an outgoing address is refused (D-035, D-213, D-395).
 */
enum OutboundUrlProblem: string
{
    case Invalid = 'invalid';
    case Scheme = 'scheme';
    case Credentials = 'credentials';
    case Fragment = 'fragment';
    case Port = 'port';
    case OwnHost = 'own_host';
    case DnsFailed = 'dns_failed';
    case Blocked = 'blocked';

    public function message(): string
    {
        return __('integrations.url_problems.'.$this->value);
    }
}
