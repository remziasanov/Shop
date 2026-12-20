<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Support\NumericHost;

/**
 * System DNS: A records through gethostbynamel() and AAAA records through dns_get_record().
 */
final class DnsHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        // A numeric-looking host that is not a canonical IP literal (0x7f000001, 127.1, 2130706433) is not resolved:
        // gethostbynamel() and curl do not read all legacy forms the same way (D-213). ImageFetcher refuses it first.
        if (NumericHost::isLegacyNumeric($host)) {
            return [];
        }

        $addresses = [];

        $v4 = @gethostbynamel($host);

        if (is_array($v4)) {
            $addresses = $v4;
        }

        $v6 = @dns_get_record($host, DNS_AAAA);

        if (is_array($v6)) {
            foreach ($v6 as $record) {
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($addresses));
    }
}
