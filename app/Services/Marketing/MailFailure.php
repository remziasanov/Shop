<?php

declare(strict_types=1);

namespace App\Services\Marketing;

/**
 * What a failed send of an advertising letter means (ML-06, ML-07, SB-12).
 */
enum MailFailure: string
{
    /** The server says «too many» or «refused by policy»: pause, try later. */
    case Limit = 'limit';

    /** The recipient address was refused for good (5xx on RCPT). */
    case Recipient = 'recipient';

    /** Nothing was handed to the server: try again. */
    case Temporary = 'temporary';

    /** The server answered with an error before accepting the letter: try again, count towards the pause. */
    case Server = 'server';

    /** The connection broke somewhere we cannot tell: never send again (better lost than twice). */
    case Ambiguous = 'ambiguous';
}
