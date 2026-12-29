<?php

declare(strict_types=1);

namespace App\Services\Integrations\Webhooks;

use App\Enums\WebhookEvent;
use App\Enums\WebhookFailure;
use App\Exceptions\OutboundUrlException;
use App\Services\Integrations\OutboundUrlGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use Throwable;

/**
 * The only place that sends a webhook (NF-177). The address is checked again, the connection is pinned to the checked
 * address, no redirect is followed, and no more than 1 KB of the answer is read (WH-06).
 */
final class WebhookSender
{
    public const CONNECT_TIMEOUT = 3;

    public const TIMEOUT = 8;

    /**
     * Seconds the check of the address (DNS) may take before the sending counts as slow. The system resolver cannot be
     * given a limit of its own, so this time is also reserved in the queue budget ({@see WebhookThrottle}).
     */
    public const CHECK_TIMEOUT = 3;

    private const BODY_LIMIT = 1024;

    public function __construct(private readonly OutboundUrlGuard $guard) {}

    /**
     * The timestamp and the signature are computed now, for every attempt (WH-05).
     *
     * @param  list<string>  $secrets
     */
    public function send(
        #[SensitiveParameter] string $url,
        #[SensitiveParameter] array $secrets,
        string $body,
        string $deliveryUuid,
        WebhookEvent $event,
    ): SendResult {
        $started = now();
        $took = static fn (): int => (int) round($started->diffInMilliseconds(now(), true));

        try {
            $target = $this->guard->check($url);
        } catch (OutboundUrlException) {
            return new SendResult(WebhookFailure::Address, null, $took(), slowCheck: $took() > self::CHECK_TIMEOUT * 1000);
        }

        $slowCheck = $took() > self::CHECK_TIMEOUT * 1000;

        $timestamp = now()->getTimestamp();
        $status = null;
        $retryAfter = null;

        try {
            $response = Http::withOptions($target->httpOptions() + [
                'on_headers' => static function (ResponseInterface $headers) use (&$status, &$retryAfter): void {
                    $status = $headers->getStatusCode();
                    $retryAfter = $headers->getHeaderLine('Retry-After');
                },
                // Aborts the transfer once the answer is longer than what is ever looked at.
                'progress' => static fn (int $total, int $downloaded): bool => $downloaded > self::BODY_LIMIT,
            ])
                ->withHeaders([
                    'User-Agent' => 'ShopWebhook/1',
                    'X-Shop-Event' => $event->value,
                    'X-Shop-Delivery' => $deliveryUuid,
                    'X-Shop-Timestamp' => (string) $timestamp,
                    'X-Shop-Signature' => WebhookSigner::header($secrets, $timestamp, $body),
                ])
                ->withoutRedirecting()
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::TIMEOUT)
                ->withBody($body, 'application/json')
                ->post($target->url);

            $status = $response->status();
            $retryAfter = $response->header('Retry-After');
        } catch (ConnectionException $e) {
            if ($status === null) {
                $failure = str_contains($e->getMessage(), 'cURL error 28') ? WebhookFailure::Timeout : WebhookFailure::Connection;

                return new SendResult($failure, null, $took(), slowCheck: $slowCheck);
            }
        } catch (Throwable) {
            if ($status === null) {
                return new SendResult(WebhookFailure::Connection, null, $took(), slowCheck: $slowCheck);
            }
        }

        $failure = match (true) {
            $status >= 200 && $status < 300 => null,
            $status >= 300 && $status < 400 => WebhookFailure::Redirect,
            $status === 410 => WebhookFailure::Gone,
            $status === 429 => WebhookFailure::RateLimited,
            default => WebhookFailure::HttpStatus,
        };

        return new SendResult($failure, $status, $took(), ctype_digit((string) $retryAfter) ? (int) $retryAfter : null, $slowCheck);
    }
}
