<?php

declare(strict_types=1);

namespace App\Support;

/**
 * A host name that ends in a number: browsers and curl (WHATWG URL «ends in a number») read such a host as an IPv4
 * address, also in legacy forms — 0x7f000001, 127.1, 2130706433, 0177.0.0.1 all mean 127.0.0.1. Only a canonical IP
 * literal may look like that; any other numeric-looking host is refused before name resolution (D-213).
 */
final class NumericHost
{
    /**
     * True when the last label is all decimal digits or «0x» followed by hex digits (an empty hex part included).
     */
    public static function endsInNumber(string $host): bool
    {
        $host = rtrim(strtolower($host), '.');

        return preg_match('/(?:^|\.)(?:0x[0-9a-f]*|[0-9]+)$/', $host) === 1;
    }

    /**
     * True for a host that is numeric-looking but not a canonical IP literal (FILTER_VALIDATE_IP).
     */
    public static function isLegacyNumeric(string $host): bool
    {
        $bare = trim($host, '[]');

        return filter_var($bare, FILTER_VALIDATE_IP) === false && self::endsInNumber($bare);
    }
}
