<?php

declare(strict_types=1);

namespace App\Services\Delivery\Carriers;

use App\Enums\CarrierCode;
use App\Enums\DeliveryFailureKind;
use App\Enums\DeliveryRequestOperation;
use App\Enums\DeliveryRequestOutcome;
use App\Enums\QuoteMode;
use App\Exceptions\CarrierFailure;
use App\Exceptions\CarrierRefusal;
use App\Services\Delivery\Carriers\Data\CarrierToken;
use App\Services\Delivery\SecretScrubber;
use App\Support\AtomicRateLimiter;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Executes the calls of the drivers (DL-09, DL-10, NF-131): HTTPS to the hosts of the driver only, no redirects, no
 * retries, short time limits, answers of at most 8 MB, several services at once. Every request is journalled, counted
 * by the limit of the service and by the breaker. Nothing is logged but the service, the operation and the kind.
 */
final class CarrierClient
{
    /** Time limits in seconds: connect, whole request. */
    public const STOREFRONT_TIMEOUTS = [2, 4];

    public const STAFF_TIMEOUTS = [3, 10];

    public const BACKGROUND_PAGE_TIMEOUTS = [3, 10];

    /** TK-04. */
    public const TRACK_TIMEOUTS = [3, 5];

    /** DL-09: everything a buyer waits for, token included. */
    public const STOREFRONT_SECONDS = 5;

    /** NF-128: a bigger answer is not read. */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** @var array<string, string> tokens used by this process, to scrub them from error texts */
    private array $used = [];

    public function __construct(
        private readonly CarrierManager $carriers,
        private readonly CarrierJournal $journal,
        private readonly CarrierBreaker $breaker,
    ) {}

    /**
     * One call; the result of the driver, or the failure or refusal is thrown.
     *
     * @template T
     *
     * @param  CarrierCall<T>  $call
     * @return T
     *
     * @throws CarrierFailure
     * @throws CarrierRefusal
     */
    public function send(CarrierCode $code, CarrierCall $call, DeliveryRequestOperation $operation, QuoteMode $mode): mixed
    {
        $result = $this->pool([$code->value => $call], $operation, $mode)[$code->value];

        if ($result instanceof CarrierFailure || $result instanceof CarrierRefusal) {
            throw $result;
        }

        return $result;
    }

    /**
     * All calls at once (DL-08). Each entry of the result is the value of the driver, a `CarrierFailure` or a
     * `CarrierRefusal`.
     *
     * @param  array<string, CarrierCall<mixed>>  $calls  by carrier code
     * @return array<string, mixed>
     */
    public function pool(array $calls, DeliveryRequestOperation $operation, QuoteMode $mode): array
    {
        if (! $mode->mayRequest()) {
            throw new LogicException('No delivery request may be made in this mode (DL-11).');
        }

        [$connect, $timeout] = match (true) {
            $operation === DeliveryRequestOperation::Points => self::BACKGROUND_PAGE_TIMEOUTS,
            $operation === DeliveryRequestOperation::Track => self::TRACK_TIMEOUTS,
            $mode === QuoteMode::Staff => self::STAFF_TIMEOUTS,
            default => self::STOREFRONT_TIMEOUTS,
        };

        $results = [];
        $http = [];
        $deadline = $mode === QuoteMode::Storefront ? microtime(true) + self::STOREFRONT_SECONDS : null;

        foreach ($calls as $key => $call) {
            $code = CarrierCode::from($key);

            // In this order: a paused service costs no budget, and a call over the limit does not take the trial slot.
            if ($mode === QuoteMode::Storefront && $this->breaker->openUntil($code) !== null) {
                $results[$key] = $this->paused($code, $operation);

                continue;
            }

            if ($this->overLimit($code)) {
                $this->journal->record($code, $operation, DeliveryRequestOutcome::Limited, DeliveryFailureKind::Limit);
                $results[$key] = new CarrierFailure(DeliveryFailureKind::Limit, 'rate limit', sent: false);

                continue;
            }

            if ($mode === QuoteMode::Storefront && ! $this->breaker->allows($code)) {
                $results[$key] = $this->paused($code, $operation);

                continue;
            }

            $token = $this->token($code, $operation, $mode, $connect, $this->remaining($timeout, $deadline));

            if ($token instanceof CarrierFailure || $token instanceof CarrierRefusal) {
                $results[$key] = $token instanceof CarrierFailure ? new CarrierFailure($token->kind, $token->getMessage(), $token->httpStatus, sent: false) : $token;

                continue;
            }

            if ($call->request === null) {
                $results[$key] = $this->finish($code, $operation, fn (): mixed => ($call->answer)(), null, 0);

                continue;
            }

            if ($token !== null) {
                $call = $call->withRequest($this->carriers->driver($code)->authorize($call->request, $token));
            }

            if (! $this->allowedUrl($code, $call->request->url ?? '')) {
                $refused = $this->refuseHost($code, $operation);
                $results[$key] = $refused instanceof CarrierFailure ? new CarrierFailure($refused->kind, $refused->getMessage(), sent: false) : $refused;
            } else {
                $http[$key] = $call;
            }
        }

        if ($http !== []) {
            $results += $this->requests($http, $operation, $connect, $this->remaining($timeout, $deadline));
        }

        return $results;
    }

    /** DL-09: what is left of the five seconds of a buyer, never under one. */
    private function remaining(int $timeout, ?float $deadline): float
    {
        return $deadline === null ? $timeout : max(1.0, min($timeout, $deadline - microtime(true)));
    }

    private function refuseHost(CarrierCode $code, DeliveryRequestOperation $operation): mixed
    {
        Log::error('Delivery request to a host that is not allowed', ['carrier' => $code->value, 'operation' => $operation->value]);

        return $this->finish($code, $operation, fn (): never => throw new CarrierFailure(DeliveryFailureKind::Network, 'host not allowed'), null, 0);
    }

    /**
     * DL-02: the access token of a service that needs one, asked like any other request (hosts, time limits, journal,
     * limit of the service) and kept encrypted for its lifetime. A change of the keys or the contour asks for a new one,
     * and so does «Проверить подключение».
     *
     * @return string|CarrierFailure|CarrierRefusal|null null = the service uses no token
     */
    private function token(CarrierCode $code, DeliveryRequestOperation $operation, QuoteMode $mode, int $connect, float $timeout): string|CarrierFailure|CarrierRefusal|null
    {
        $driver = $this->carriers->driver($code);
        $call = $driver->tokenCall();

        if ($call === null) {
            return null;
        }

        $key = $this->tokenKey($code);
        $stored = $operation === DeliveryRequestOperation::Check ? null : Cache::get($key);

        if (is_string($stored)) {
            try {
                return $this->used[$code->value] = Crypt::decryptString($stored);
            } catch (DecryptException) {
                Cache::forget($key);
            }
        }

        if ($this->overLimit($code)) {
            $this->journal->record($code, DeliveryRequestOperation::Token, DeliveryRequestOutcome::Limited, DeliveryFailureKind::Limit);

            return new CarrierFailure(DeliveryFailureKind::Limit, 'rate limit');
        }

        $result = match (true) {
            $call->request === null => $this->finish($code, DeliveryRequestOperation::Token, fn (): mixed => ($call->answer)(), null, 0),
            ! $this->allowedUrl($code, $call->request->url) => $this->refuseHost($code, DeliveryRequestOperation::Token),
            default => $this->requests([$code->value => $call], DeliveryRequestOperation::Token, $connect, $timeout)[$code->value],
        };

        if (! $result instanceof CarrierToken) {
            return $result instanceof CarrierRefusal || $result instanceof CarrierFailure ? $result : new CarrierFailure(DeliveryFailureKind::Parse, 'no token');
        }

        if ($result->lifetimeSeconds > 60) {
            Cache::put($key, Crypt::encryptString($result->value), $result->lifetimeSeconds - 60);
        }

        return $this->used[$code->value] = $result->value;
    }

    private function tokenKey(CarrierCode $code): string
    {
        return 'delivery:access:'.$code->value.':'.$this->carriers->fingerprint($code);
    }

    private function overLimit(CarrierCode $code): bool
    {
        return AtomicRateLimiter::hit('delivery:rate:'.$code->value, 60) > $this->carriers->config($code)->requestsPerMinute;
    }

    private function paused(CarrierCode $code, DeliveryRequestOperation $operation): CarrierFailure
    {
        if ($this->breaker->claimJournal($code)) {
            $this->journal->record($code, $operation, DeliveryRequestOutcome::Breaker);
        }

        return new CarrierFailure(DeliveryFailureKind::Limit, 'paused', sent: false);
    }

    /**
     * @param  array<string, CarrierCall<mixed>>  $calls
     * @return array<string, mixed>
     */
    private function requests(array $calls, DeliveryRequestOperation $operation, int $connect, float $timeout): array
    {
        $started = microtime(true);
        $oversized = [];

        try {
            $responses = Http::pool(function (Pool $pool) use ($calls, $connect, $timeout, &$oversized): void {
                foreach ($calls as $key => $call) {
                    $request = $call->request ?? throw new LogicException('No request.');
                    $options = array_filter(['query' => $request->query, 'json' => $request->json, 'form_params' => $request->form], fn (mixed $v): bool => $v !== null && $v !== []);

                    $pool->as($key)
                        ->withOptions([
                            'allow_redirects' => false,
                            'progress' => self::sizeGuard(function () use (&$oversized, $key): void {
                                $oversized[$key] = true;
                            }),
                        ])
                        ->connectTimeout($connect)
                        ->timeout($timeout)
                        ->withHeaders($request->headers)
                        ->send($request->method, $request->url, $options);
                }
            });
        } catch (Throwable $e) {
            $responses = array_fill_keys(array_keys($calls), $e);
        }

        $elapsed = (int) round((microtime(true) - $started) * 1000);
        $results = [];

        foreach ($calls as $key => $call) {
            $code = CarrierCode::from($key);
            $response = $responses[$key] ?? null;
            $status = $response instanceof Response ? $response->status() : null;

            $large = isset($oversized[$key]);

            $results[$key] = $this->finish($code, $operation, fn (): mixed => $this->read($response, $call, $large), $status, $elapsed);
        }

        return $results;
    }

    /**
     * The cURL `progress` callback of one request: notes an answer over the limit and stops reading it. With a
     * `Content-Length` header the body may still arrive as a 200, so {@see failureOf()} looks at the note.
     *
     * @param  Closure(): void  $note
     * @return Closure(int|float, int|float): void
     */
    public static function sizeGuard(Closure $note): Closure
    {
        return static function (int|float $total, int|float $received) use ($note): void {
            if ($total > self::MAX_BYTES || $received > self::MAX_BYTES) {
                $note();

                throw new RuntimeException('answer too large');
            }
        };
    }

    /**
     * DL-03: the failure an answer stands for; null when the driver is to read it.
     *
     * @param  mixed  $response  what the client gave back: a response or an exception
     * @param  bool  $oversized  the size guard stopped the transfer
     */
    public static function failureOf(mixed $response, bool $oversized): ?CarrierFailure
    {
        $status = $response instanceof Response ? $response->status() : null;

        if ($oversized || ($response instanceof Response && ((int) $response->header('Content-Length') > self::MAX_BYTES || strlen($response->body()) > self::MAX_BYTES))) {
            return new CarrierFailure(DeliveryFailureKind::Size, 'answer too large', $status);
        }

        if (! $response instanceof Response) {
            $message = $response instanceof Throwable ? $response->getMessage() : 'no answer';

            return new CarrierFailure(str_contains($message, 'timed out') || str_contains($message, 'cURL error 28') ? DeliveryFailureKind::Timeout : DeliveryFailureKind::Network, $message);
        }

        $kind = match (true) {
            $status >= 500 => DeliveryFailureKind::ServerError,
            $status === 401, $status === 403 => DeliveryFailureKind::Auth,
            $status === 429 => DeliveryFailureKind::Limit,
            $response->redirect() => DeliveryFailureKind::Parse,
            default => null,
        };

        return $kind === null ? null : new CarrierFailure($kind, 'HTTP '.$status, $status);
    }

    /**
     * @param  CarrierCall<mixed>  $call
     */
    private function read(mixed $response, CarrierCall $call, bool $oversized): mixed
    {
        $failure = self::failureOf($response, $oversized);

        if ($failure !== null) {
            throw $failure;
        }

        return ($call->parse ?? throw new LogicException('No parser.'))($response);
    }

    /**
     * Runs the reading of an answer and records its outcome.
     */
    private function finish(CarrierCode $code, DeliveryRequestOperation $operation, callable $read, ?int $status, int $duration): mixed
    {
        try {
            $value = $read();
            $this->journal->record($code, $operation, DeliveryRequestOutcome::Ok, null, $status, $duration);

            // A token alone does not show that the service works again.
            if ($operation !== DeliveryRequestOperation::Token) {
                $this->breaker->success($code);
            }

            return $value;
        } catch (CarrierRefusal $e) {
            $this->journal->record($code, $operation, DeliveryRequestOutcome::Refusal, null, $status, $duration);
            $this->breaker->success($code);

            return new CarrierRefusal($this->scrub($code, $e->getMessage()));
        } catch (Throwable $e) {
            $kind = $e instanceof CarrierFailure ? $e->kind : DeliveryFailureKind::Parse;
            $this->journal->record($code, $operation, DeliveryRequestOutcome::Failure, $kind, $status, $duration);
            // A refused key or a test of the connection must not pause the storefront by itself.
            if ($operation !== DeliveryRequestOperation::Check) {
                $this->breaker->failure($code);
            }

            // A token the service no longer takes is asked for again.
            if ($kind === DeliveryFailureKind::Auth && $operation !== DeliveryRequestOperation::Token) {
                Cache::forget($this->tokenKey($code));
            }

            return new CarrierFailure($kind, $this->scrub($code, $e->getMessage()), $status, $e instanceof CarrierFailure ? $e->sent : true);
        }
    }

    private function scrub(CarrierCode $code, string $text): string
    {
        return SecretScrubber::scrub($text, [...array_values($this->carriers->secrets($code)), $this->used[$code->value] ?? null]);
    }

    private function allowedUrl(CarrierCode $code, string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ! isset($parts['user']) && ! isset($parts['port'])
            && in_array(strtolower((string) ($parts['host'] ?? '')), $this->carriers->driver($code)->hosts($this->carriers->config($code)), true);
    }
}
