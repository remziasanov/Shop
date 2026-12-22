<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Enums\OrderChannel;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Where the visitor first came from (AN-13…AN-17): the UTM labels, the host of the external referrer, the landing path
 * and the moment of that visit. Every instance holds values that passed the limits of AN-14, whatever they were built
 * from (a query string, the session or the cookie).
 */
final readonly class TrafficSource
{
    public const LABELS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    /** The columns of `orders` written by the snapshot (AN-16). */
    public const COLUMNS = [...self::LABELS, 'referrer_host', 'landing_path', 'source_seen_at'];

    /** AN-15: the order in which fields are shortened until the cookie value fits. */
    private const CUT_ORDER = ['landing_path', 'utm_content', 'utm_term', 'utm_campaign', 'referrer_host', 'utm_medium', 'utm_source'];

    /** AN-15: the cookie value in bytes. */
    public const MAX_BYTES = 1024;

    private const UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';

    private function __construct(
        public ?string $utmSource,
        public ?string $utmMedium,
        public ?string $utmCampaign,
        public ?string $utmTerm,
        public ?string $utmContent,
        public ?string $referrerHost,
        public ?string $landingPath,
        public CarbonImmutable $seenAt,
    ) {}

    /**
     * Null when nothing names a source (neither a label `utm_source` nor a referrer host).
     *
     * @param  array<array-key, mixed>  $values  keys of {@see self::COLUMNS}; `source_seen_at` is a Unix time
     */
    public static function from(array $values): ?self
    {
        $source = self::label($values['utm_source'] ?? null);
        $host = self::host($values['referrer_host'] ?? null);

        if ($source === null && $host === null) {
            return null;
        }

        return new self(
            $source,
            self::label($values['utm_medium'] ?? null),
            self::label($values['utm_campaign'] ?? null),
            self::label($values['utm_term'] ?? null),
            self::label($values['utm_content'] ?? null),
            $host,
            self::path($values['landing_path'] ?? null),
            self::moment($values['source_seen_at'] ?? null),
        );
    }

    /**
     * AN-14: up to 100 characters of letters, digits, spaces and `- _ . : / | +`; an empty label is null.
     */
    public static function label(mixed $value): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        $clean = preg_replace('/[^\p{L}\p{Nd} \-_.:\/|+]+/u', '', $value);

        if ($clean === null) {
            return null;
        }

        $clean = trim(mb_substr(trim($clean), 0, 100));

        return $clean === '' ? null : $clean;
    }

    /**
     * A bare host name in lower case, up to 100 characters; anything else is dropped as a whole.
     */
    public static function host(mixed $value): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        $host = mb_strtolower($value);

        return mb_strlen($host) <= 100 && preg_match('/^[\p{L}\p{Nd}_\-]+(\.[\p{L}\p{Nd}_\-]+)*\.?$/uD', $host) === 1 ? $host : null;
    }

    /**
     * A path without a query, up to 200 characters. A path with a UUID (an order page) is not kept.
     */
    public static function path(mixed $value): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || preg_match('/^\/[^?#\p{C}]*$/uD', $value) !== 1) {
            return null;
        }

        return preg_match(self::UUID, $value) === 1 ? null : mb_substr($value, 0, 200);
    }

    /**
     * The snapshot of a request (AN-16).
     *
     * @return array<string, string|CarbonImmutable|null>
     */
    public function columns(): array
    {
        return [...$this->values(), 'source_seen_at' => $this->seenAt];
    }

    /**
     * @return array<string, string|int|null> what is kept in the session
     */
    public function toArray(): array
    {
        return [...$this->values(), 'source_seen_at' => $this->seenAt->getTimestamp()];
    }

    /**
     * AN-15: compact JSON of at most {@see self::MAX_BYTES} bytes. Fields are shortened by characters, each only as far
     * as needed, in the order of {@see self::CUT_ORDER}; a field shortened to nothing is left out.
     */
    public function encode(): string
    {
        $data = array_filter($this->toArray(), fn (string|int|null $value): bool => $value !== null);
        $json = self::json($data);

        foreach (self::CUT_ORDER as $field) {
            while (strlen($json) > self::MAX_BYTES && isset($data[$field])) {
                $cut = mb_substr((string) $data[$field], 0, -1);

                if ($cut === '') {
                    unset($data[$field]);
                } else {
                    $data[$field] = $cut;
                }

                $json = self::json($data);
            }
        }

        return $json;
    }

    /**
     * Null for a value that is too long or cannot be parsed.
     */
    public static function decode(string $value): ?self
    {
        if (strlen($value) > self::MAX_BYTES) {
            return null;
        }

        $data = json_decode($value, true);

        return is_array($data) ? self::from($data) : null;
    }

    /**
     * AN-17, AN-18: what the admin panel shows as the source of a request: its labels, else the promo link, else the
     * referrer host, else the channel. Reads the `promoLink` relation.
     */
    public static function describe(Order $order): string
    {
        if ($order->utm_source !== null) {
            return $order->utm_medium === null ? $order->utm_source : $order->utm_source.' / '.$order->utm_medium;
        }

        if ($order->promo_link_id !== null && $order->promoLink !== null) {
            return $order->promoLink->name;
        }

        return $order->referrer_host ?? ($order->channel ?? OrderChannel::Web)->label();
    }

    /**
     * @return array<string, string|null>
     */
    private function values(): array
    {
        return [
            'utm_source' => $this->utmSource,
            'utm_medium' => $this->utmMedium,
            'utm_campaign' => $this->utmCampaign,
            'utm_term' => $this->utmTerm,
            'utm_content' => $this->utmContent,
            'referrer_host' => $this->referrerHost,
            'landing_path' => $this->landingPath,
        ];
    }

    /**
     * @param  array<string, string|int|null>  $data
     */
    private static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function moment(mixed $value): CarbonImmutable
    {
        try {
            $time = is_int($value) ? CarbonImmutable::createFromTimestamp($value) : null;
        } catch (Throwable) {
            $time = null;
        }

        // A timestamp column holds 1970…2038; a value outside the plausible range becomes «now».
        if ($time === null || $time->year < 2020 || $time->isAfter(now()->addDay())) {
            $time = CarbonImmutable::now();
        }

        return $time->setTimezone((string) config('app.timezone'));
    }
}
