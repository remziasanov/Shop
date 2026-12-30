<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * IX-08: what the document sum of CommerceML holds when a gift certificate paid a part of the request.
 */
enum ExchangeOrdersDocumentTotal: string
{
    /** The total minus the certificate, spread over the rows (literally IX-08). */
    case NetOfCertificate = 'net_of_certificate';

    /** The full total of the request; the certificate is not spread over the rows. */
    case Full = 'full';
}
