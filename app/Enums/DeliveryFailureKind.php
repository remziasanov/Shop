<?php

declare(strict_types=1);

namespace App\Enums;

/** DL-14: kind of a failed request. */
enum DeliveryFailureKind: string
{
    case Network = 'network';
    case Timeout = 'timeout';
    case ServerError = 'server_error';
    case Auth = 'auth';
    case Limit = 'limit';
    case Parse = 'parse';
    /** An answer over the size limit (NF-128). */
    case Size = 'size';
}
