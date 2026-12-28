<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Enums\OutboundUrlProblem;
use App\Exceptions\OutboundUrlException;
use App\Services\Import\HostResolver;
use App\Services\Import\ImageFetcher;
use App\Support\NumericHost;
use App\Support\TrustedHosts;
use SensitiveParameter;

/**
 * The single guard of outgoing requests to addresses typed in by people (D-035, D-213, D-395, NF-177): no credentials,
 * a canonical host, every resolved address public, and the connection pinned to the checked address
 * ({@see OutboundTarget}).
 *
 * {@see check()} is the rule of stage 36 (webhooks and exchange files): `https` only, no fragment, port 443 or
 * 1024–65535, not the shop itself. It is called when an address is saved and again before every request (the name may
 * point somewhere else by then). Redirects are never followed by the client: a caller that follows them checks every
 * hop with {@see check()}. {@see resolve()} holds the common checks and also serves the photo import
 * ({@see ImageFetcher}).
 */
final class OutboundUrlGuard
{
    public const MAX_URL_LENGTH = 2048;

    /** @var list<array{string, int}> Blocked IPv4 ranges (network, prefix bits). */
    private const BLOCKED_V4 = [
        ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
        ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24], ['192.168.0.0', 16],
        ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
    ];

    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * The stage 36 check of an address (WH-06, IX-03).
     *
     * @throws OutboundUrlException
     */
    public function check(#[SensitiveParameter] string $url): OutboundTarget
    {
        return $this->inspect($url, ['https'], strict: true);
    }

    /**
     * The common checks for the given schemes: the photo import allows `http` too.
     *
     * @param  list<string>  $schemes
     *
     * @throws OutboundUrlException
     */
    public function resolve(#[SensitiveParameter] string $url, array $schemes): OutboundTarget
    {
        return $this->inspect($url, $schemes, strict: false);
    }

    /**
     * Whether an IP address is public and routable (the only kind we connect to).
     */
    public static function isPublicAddress(string $ip): bool
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            return self::isPublicV4($packed);
        }

        // IPv4-mapped (::ffff:a.b.c.d) and IPv4-compatible (::a.b.c.d): judge the embedded IPv4 address.
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return self::isPublicV4(substr($packed, 12, 4));
        }

        if (str_starts_with($packed, str_repeat("\0", 12)) && $packed !== str_repeat("\0", 16) && $packed !== str_repeat("\0", 15)."\x01") {
            return self::isPublicV4(substr($packed, 12, 4));
        }

        $first = ord($packed[0]);

        // Only global unicast 2000::/3 is public; everything else (::/8, fc00::/7, fe80::/10, ff00::/8 …) is not.
        if (($first & 0xE0) !== 0x20) {
            return false;
        }

        // 6to4 (2002::/16) carries an IPv4 address in bits 16–47.
        if (str_starts_with($packed, "\x20\x02")) {
            return self::isPublicV4(substr($packed, 2, 4));
        }

        // 2001::/23 (IETF protocol assignments, Teredo), 2001:db8::/32 (documentation), 3fff::/20 (documentation).
        if (str_starts_with($packed, "\x20\x01") && (ord($packed[2]) & 0xFE) === 0x00) {
            return false;
        }

        if (str_starts_with($packed, "\x20\x01\x0d\xb8")) {
            return false;
        }

        if (str_starts_with($packed, "\x3f\xff") && (ord($packed[2]) & 0xF0) === 0x00) {
            return false;
        }

        return true;
    }

    private static function isPublicV4(string $packed): bool
    {
        $long = (int) sprintf('%u', ip2long(inet_ntop($packed) ?: '0.0.0.0'));

        foreach (self::BLOCKED_V4 as [$network, $bits]) {
            $mask = (-1 << (32 - $bits)) & 0xFFFFFFFF;

            if (($long & $mask) === ((int) sprintf('%u', ip2long($network)) & $mask)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $schemes
     *
     * @throws OutboundUrlException
     */
    private function inspect(#[SensitiveParameter] string $url, array $schemes, bool $strict): OutboundTarget
    {
        if ($url === '' || strlen($url) > self::MAX_URL_LENGTH || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            throw new OutboundUrlException(OutboundUrlProblem::Invalid);
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new OutboundUrlException(OutboundUrlProblem::Invalid);
        }

        $scheme = strtolower($parts['scheme']);

        if (! in_array($scheme, $schemes, true)) {
            throw new OutboundUrlException(OutboundUrlProblem::Scheme);
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new OutboundUrlException(OutboundUrlProblem::Credentials);
        }

        if ($strict && str_contains($url, '#')) {
            throw new OutboundUrlException(OutboundUrlProblem::Fragment);
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $host = rtrim($host, '.');

        if ($host === '') {
            throw new OutboundUrlException(OutboundUrlProblem::Invalid);
        }

        if (preg_match('/[^\x20-\x7e]/', $host) === 1) {
            // guzzlehttp/psr7 deprecates non-ASCII hosts (psr7 4.0 rejects them): the request goes to the punycode
            // host the DNS check and the IP pin use.
            $host = $this->toAsciiHost($host);
        }

        // Always rebuilt from the normalised host (lower case, no trailing dot, punycode): libcurl matches the
        // CURLOPT_RESOLVE pin against the host of the URL byte for byte, so `name.` would miss the pin `name:443:ip`
        // and be resolved again (DNS rebinding). Scheme, port, path, query and fragment stay as they were.
        $url = $scheme.'://'.(str_contains($host, ':') ? '['.$host.']' : $host)
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .($parts['path'] ?? '')
            .(isset($parts['query']) ? '?'.$parts['query'] : '')
            .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');

        // The host that is checked and pinned must be exactly the host that is requested.
        $requested = parse_url($url);
        $requestedHost = $requested === false ? '' : (string) ($requested['host'] ?? '');

        if ($requested === false || (str_starts_with($requestedHost, '[') ? trim($requestedHost, '[]') : $requestedHost) !== $host
            || isset($requested['user']) || isset($requested['pass'])) {
            throw new OutboundUrlException(OutboundUrlProblem::Invalid);
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;

        // curl reads a host that ends in a number as an IPv4 address in a legacy form (0x7f000001, 127.1, 2130706433,
        // 0177.0.0.1): it would connect there instead of to the checked and pinned address. Only a canonical IP literal
        // may be numeric (D-213).
        if (NumericHost::isLegacyNumeric($host)) {
            throw new OutboundUrlException(OutboundUrlProblem::Invalid);
        }

        // A host name may only consist of letters, digits, dots, hyphens and underscores (after the IDN conversion
        // above). curl decodes percent-encoding (127%2e0%2e0%2e1) and other forms in the URL host but not in the
        // CURLOPT_RESOLVE pin, so such a host would connect around the pin (security audit SEC2-02, D-213).
        if (! $literal && preg_match('/^[a-z0-9_.-]+$/', $host) !== 1) {
            throw new OutboundUrlException(OutboundUrlProblem::Invalid);
        }

        if ($strict) {
            if ($port !== 443 && $port < 1024) {
                throw new OutboundUrlException(OutboundUrlProblem::Port);
            }

            if ($this->isOwnHost($host)) {
                throw new OutboundUrlException(OutboundUrlProblem::OwnHost);
            }
        }

        $addresses = $this->resolver->resolve($host);

        if ($addresses === []) {
            throw new OutboundUrlException(OutboundUrlProblem::DnsFailed);
        }

        foreach ($addresses as $address) {
            if (! self::isPublicAddress($address)) {
                throw new OutboundUrlException(OutboundUrlProblem::Blocked);
            }
        }

        return new OutboundTarget($url, $host, $port, $addresses[0], $literal);
    }

    /**
     * The shop itself (APP_URL, its www./bare twin, the extra hosts) and «localhost».
     */
    private function isOwnHost(string $host): bool
    {
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return true;
        }

        $canonical = TrustedHosts::canonical();

        return $canonical !== null && in_array($host, [$canonical, ...TrustedHosts::redirectedHosts($canonical)], true);
    }

    /**
     * Strict IDNA conversion of a non-ASCII host: STD3 rules keep full-width delimiters (／ ＃ ？ ＠ ：) from turning into
     * ASCII ones, so the result is always a plain host name.
     *
     * @throws OutboundUrlException
     */
    private function toAsciiHost(string $host): string
    {
        if (! function_exists('idn_to_ascii')) {
            throw new OutboundUrlException(OutboundUrlProblem::Invalid);
        }

        $flags = IDNA_USE_STD3_RULES | IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ;
        $info = [];
        $ascii = idn_to_ascii($host, $flags, INTL_IDNA_VARIANT_UTS46, $info);

        if ($ascii === false || ($info['errors'] ?? 1) !== 0 || ! self::isPlainHostname(strtolower($ascii))) {
            throw new OutboundUrlException(OutboundUrlProblem::Invalid);
        }

        return strtolower($ascii);
    }

    /**
     * Dot-separated labels of [a-z0-9-], 1-63 characters each, no leading or trailing hyphen, 253 characters at most.
     */
    private static function isPlainHostname(string $host): bool
    {
        return strlen($host) <= 253
            && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $host) === 1;
    }
}
