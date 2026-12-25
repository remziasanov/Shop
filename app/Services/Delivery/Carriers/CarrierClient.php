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
use App\Services\Delivery\SecretScrubber;
use App\Support\AtomicRateLimiter;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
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

    public const BACKGROUND_PAGE_TIMEOUTS = [3, 15];

    /** NF-128: a bigger answer is not read. */
    public const MAX_BYTES = 8 * 1024 * 1024;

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
        if ($mode === QuoteMode::Stored) {
            throw new LogicException('No delivery request may be made in the stored mode (DL-11).');
        }

        [$connect, $timeout] = match (true) {
            $operation === DeliveryRequestOperation::Points => self::BACKGROUND_PAGE_TIMEOUTS,
            $mode === QuoteMode::Staff => self::STAFF_TIMEOUTS,
            default => self::STOREFRONT_TIMEOUTS,
        };

        $results = [];
        $http = [];

        foreach ($calls as $key => $call) {
            $code = CarrierCode::from($key);

            if ($mode === QuoteMode::Storefront && ! $this->breaker->allows($code)) {
                $this->journal->record($code, $operation, DeliveryRequestOutcome::Breaker);
                $results[$key] = new CarrierFailure(DeliveryFailureKind::Limit, 'paused');

                continue;
            }

            if (AtomicRateLimiter::hit('delivery:rate:'.$key, 60) > $this->carriers->config($code)->requestsPerMinute) {
                $this->journal->record($code, $operation, DeliveryRequestOutcome::Limited, DeliveryFailureKind::Limit);
                $results[$key] = new CarrierFailure(DeliveryFailureKind::Limit, 'rate limit');

                continue;
            }

            if ($call->request === null) {
                $results[$key] = $this->finish($code, $operation, fn (): mixed => ($call->answer)(), null, 0);
            } elseif (! $this->allowedUrl($code, $call->request->url)) {
                Log::error('Delivery request to a host that is not allowed', ['carrier' => $key, 'operation' => $operation->value]);
                $results[$key] = $this->finish($code, $operation, fn (): never => throw new CarrierFailure(DeliveryFailureKind::Network, 'host not allowed'), null, 0);
            } else {
                $http[$key] = $call;
            }
        }

        if ($http !== []) {
            $results += $this->requests($http, $operation, $connect, $timeout);
        }

        return $results;
    }

    /**
     * @param  array<string, CarrierCall<mixed>>  $calls
     * @return array<string, mixed>
     */
    private function requests(array $calls, DeliveryRequestOperation $operation, int $connect, int $timeout): array
    {
        $started = microtime(true);

        try {
            $responses = Http::pool(function (Pool $pool) use ($calls, $connect, $timeout): void {
                foreach ($calls as $key => $call) {
                    $request = $call->request ?? throw new LogicException('No request.');
                    $options = array_filter(['query' => $request->query, 'json' => $request->json, 'form_params' => $request->form], fn (mixed $v): bool => $v !== null && $v !== []);

                    $pool->as($key)
                        ->withOptions([
                            'allow_redirects' => false,
                            'progress' => static function (int|float $total, int|float $received): void {
                                if ($total > self::MAX_BYTES || $received > self::MAX_BYTES) {
                                    throw new RuntimeException('answer too large');
                                }
                            },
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

            $results[$key] = $this->finish($code, $operation, fn (): mixed => $this->read($response, $call), $status, $elapsed);
        }

        return $results;
    }

    /**
     * @param  CarrierCall<mixed>  $call
     */
    private function read(mixed $response, CarrierCall $call): mixed
    {
        if (! $response instanceof Response) {
            $message = $response instanceof Throwable ? $response->getMessage() : 'no answer';

            throw new CarrierFailure(match (true) {
                str_contains($message, 'answer too large') => DeliveryFailureKind::Parse,
                str_contains($message, 'timed out'), str_contains($message, 'cURL error 28') => DeliveryFailureKind::Timeout,
                default => DeliveryFailureKind::Network,
            }, $message);
        }

        $status = $response->status();

        if ($status >= 500) {
            throw new CarrierFailure(DeliveryFailureKind::ServerError, 'HTTP '.$status, $status);
        }

        if ($status === 401 || $status === 403) {
            throw new CarrierFailure(DeliveryFailureKind::Auth, 'HTTP '.$status, $status);
        }

        if ($status === 429) {
            throw new CarrierFailure(DeliveryFailureKind::Limit, 'HTTP '.$status, $status);
        }

        if ($response->redirect() || strlen($response->body()) > self::MAX_BYTES) {
            throw new CarrierFailure(DeliveryFailureKind::Parse, 'unexpected answer', $status);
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
            $this->breaker->success($code);

            return $value;
        } catch (CarrierRefusal $e) {
            $this->journal->record($code, $operation, DeliveryRequestOutcome::Refusal, null, $status, $duration);
            $this->breaker->success($code);

            return new CarrierRefusal(SecretScrubber::scrub($e->getMessage(), $this->carriers->secrets($code)));
        } catch (Throwable $e) {
            $kind = $e instanceof CarrierFailure ? $e->kind : DeliveryFailureKind::Parse;
            $this->journal->record($code, $operation, DeliveryRequestOutcome::Failure, $kind, $status, $duration);
            // A refused key or a test of the connection must not pause the storefront by itself.
            if ($operation !== DeliveryRequestOperation::Check) {
                $this->breaker->failure($code);
            }

            return new CarrierFailure($kind, SecretScrubber::scrub($e->getMessage(), $this->carriers->secrets($code)), $status);
        }
    }

    private function allowedUrl(CarrierCode $code, string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ! isset($parts['user']) && ! isset($parts['port'])
            && in_array(strtolower((string) ($parts['host'] ?? '')), $this->carriers->driver($code)->hosts($this->carriers->config($code)), true);
    }
}
