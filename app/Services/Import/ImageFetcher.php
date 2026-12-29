<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Enums\OutboundUrlProblem;
use App\Exceptions\ImageFetchDeadlineException;
use App\Exceptions\ImageFetchException;
use App\Exceptions\OutboundUrlException;
use App\Services\Integrations\OutboundTarget;
use App\Services\Integrations\OutboundUrlGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * SSRF-safe photo download for the import (IM-11, D-035).
 *
 * Per request: only http/https; the address checks and the connection pin are those of {@see OutboundUrlGuard}
 * (the host is resolved through the injectable {@see HostResolver}, every address must be public, CURLOPT_RESOLVE
 * pins the connection, so DNS rebinding between check and connect is not possible).
 * Redirects are followed manually (at most {@see MAX_REDIRECTS}) and every hop is validated again.
 * Limits: 15 s per request (20 s for the whole fetch), 10 MB (Content-Length, curl progress and the final
 * file size), `Content-Type: image/*` plus a `getimagesize()` check, one retry after a connection error or a
 * 5xx answer (only when the first attempt failed quickly).
 *
 * With an external deadline ({@see fetch()}) the request timeout is `min(15 s, remaining - RESERVE)`; a download is not
 * started when less than {@see MIN_WINDOW} seconds remain ({@see ImageFetchDeadlineException}), so a step that
 * respects the deadline ends in time (IM-10: ≤ 20 s per browser request).
 *
 * Proxies from the environment (HTTP_PROXY/HTTPS_PROXY) are explicitly disabled: the connection is pinned to the
 * checked IP with CURLOPT_RESOLVE, which a proxy would bypass (it would resolve the host itself).
 *
 * The body is streamed into the target file (`sink`), never held in memory. Works with `Http::fake()`.
 */
final class ImageFetcher
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public const MAX_REDIRECTS = 3;

    public const REQUEST_TIMEOUT = 15.0;

    public const CONNECT_TIMEOUT = 5.0;

    public const TOTAL_TIMEOUT = 20.0;

    /** Seconds kept free before the external deadline (processing the downloaded image, response). */
    public const DEADLINE_RESERVE = 2.0;

    /** A download needs at least this many seconds until the deadline (reserve + a usable timeout). */
    public const MIN_WINDOW = 4.0;

    /** A failed first attempt is retried only when it failed within this many seconds. */
    private const RETRY_WITHIN = 5.0;

    /** @var list<int> */
    private const ALLOWED_IMAGE_TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP];

    private readonly OutboundUrlGuard $guard;

    public function __construct(HostResolver $resolver)
    {
        $this->guard = new OutboundUrlGuard($resolver);
    }

    /**
     * Download an image into $targetPath.
     *
     * @param  float|null  $deadline  microtime(true) by which the whole step must be finished
     *
     * @throws ImageFetchException with a translated message; the target file is removed on failure
     * @throws ImageFetchDeadlineException when the deadline leaves no time for a download
     */
    public function fetch(string $url, string $targetPath, ?float $deadline = null): void
    {
        try {
            $this->download(trim($url), $targetPath, $deadline);
        } catch (Throwable $e) {
            @unlink($targetPath);

            if ($e instanceof ImageFetchDeadlineException) {
                throw $e;
            }

            throw $e instanceof ImageFetchException ? $e : new ImageFetchException(__('import_process.fetch.connection'), 0, $e);
        }
    }

    /**
     * Whether an IP address is public and routable (the only kind we connect to).
     */
    public static function isPublicAddress(string $ip): bool
    {
        return OutboundUrlGuard::isPublicAddress($ip);
    }

    private function download(string $url, string $targetPath, ?float $external): void
    {
        $deadline = microtime(true) + self::TOTAL_TIMEOUT;

        if ($external !== null) {
            if ($external - microtime(true) < self::MIN_WINDOW) {
                throw new ImageFetchDeadlineException;
            }

            $deadline = min($deadline, $external - self::DEADLINE_RESERVE);
        }

        $bound = $external !== null;
        $current = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->prepare($current);
            $response = $this->request($target, $targetPath, $deadline, $bound);

            if (in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                $location = trim($response->header('Location'));

                if ($location === '') {
                    throw new ImageFetchException(__('import_process.fetch.http_status', ['status' => $response->status()]));
                }

                $current = $this->absoluteLocation($location, $current);

                continue;
            }

            if (! $response->successful()) {
                throw new ImageFetchException(__('import_process.fetch.http_status', ['status' => $response->status()]));
            }

            $this->assertImage($response, $targetPath);

            return;
        }

        throw new ImageFetchException(__('import_process.fetch.too_many_redirects'));
    }

    /**
     * Validate a URL and resolve it to a pinned, public address ({@see OutboundUrlGuard}).
     *
     * @throws ImageFetchException
     */
    private function prepare(string $url): OutboundTarget
    {
        try {
            return $this->guard->resolve($url, ['http', 'https']);
        } catch (OutboundUrlException $e) {
            throw new ImageFetchException(__(match ($e->problem) {
                OutboundUrlProblem::Scheme => 'import_process.fetch.scheme',
                OutboundUrlProblem::Credentials => 'import_process.fetch.credentials',
                OutboundUrlProblem::DnsFailed => 'import_process.fetch.dns_failed',
                OutboundUrlProblem::Blocked => 'import_process.fetch.host_blocked',
                default => 'import_process.fetch.invalid_url',
            }), 0, $e);
        }
    }

    /**
     * One request with the connect pin, with a single quick retry.
     *
     * @throws ImageFetchException
     */
    private function request(OutboundTarget $target, string $sink, float $deadline, bool $bound): Response
    {
        $started = microtime(true);

        $attempt = 0;

        while (true) {
            $attempt++;
            $remaining = $deadline - microtime(true);

            if ($remaining < 1.0) {
                throw $bound ? new ImageFetchDeadlineException : new ImageFetchException(__('import_process.fetch.connection'));
            }

            $aborted = false;

            try {
                $response = Http::withOptions([
                    'sink' => $sink,
                    // Never use a proxy from the environment: the IP pin (CURLOPT_RESOLVE) must always apply.
                    'proxy' => '',
                    'curl' => $target->curlOptions(),
                    // Truthy return aborts the transfer: the body is capped even without Content-Length.
                    'progress' => static function (int $downloadTotal, int $downloaded) use (&$aborted): bool {
                        if ($downloaded > self::MAX_BYTES || $downloadTotal > self::MAX_BYTES) {
                            $aborted = true;

                            return true;
                        }

                        return false;
                    },
                ])
                    ->withHeaders(['Accept' => 'image/*', 'User-Agent' => 'ShopImporter/1.0'])
                    ->withoutRedirecting()
                    ->connectTimeout(self::CONNECT_TIMEOUT)
                    ->timeout(min(self::REQUEST_TIMEOUT, $remaining))
                    ->get($target->url);
            } catch (ConnectionException $e) {
                if ($aborted) {
                    throw new ImageFetchException(__('import_process.fetch.too_big', ['max' => intdiv(self::MAX_BYTES, 1048576)]), 0, $e);
                }

                if ($attempt === 1 && microtime(true) - $started < self::RETRY_WITHIN) {
                    continue;
                }

                throw new ImageFetchException(__('import_process.fetch.connection'), 0, $e);
            }

            if ($response->serverError() && $attempt === 1 && microtime(true) - $started < self::RETRY_WITHIN) {
                continue;
            }

            return $response;
        }
    }

    private function absoluteLocation(string $location, string $current): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location) === 1) {
            return $location;
        }

        $parts = parse_url($current);
        $scheme = $parts['scheme'] ?? 'http';
        $authority = ($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }

        if (str_starts_with($location, '/')) {
            return $scheme.'://'.$authority.$location;
        }

        $directory = rtrim(dirname($parts['path'] ?? '/'), '/');

        return $scheme.'://'.$authority.$directory.'/'.$location;
    }

    /**
     * @throws ImageFetchException
     */
    private function assertImage(Response $response, string $path): void
    {
        $type = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));

        if (! str_starts_with($type, 'image/') || $type === 'image/svg+xml') {
            throw new ImageFetchException(__('import_process.fetch.not_image'));
        }

        $length = (int) $response->header('Content-Length');

        if ($length > self::MAX_BYTES) {
            throw new ImageFetchException(__('import_process.fetch.too_big', ['max' => intdiv(self::MAX_BYTES, 1048576)]));
        }

        $size = is_file($path) ? filesize($path) : false;

        if ($size === false) {
            throw new ImageFetchException(__('import_process.fetch.storage'));
        }

        if ($size > self::MAX_BYTES) {
            throw new ImageFetchException(__('import_process.fetch.too_big', ['max' => intdiv(self::MAX_BYTES, 1048576)]));
        }

        $info = $size > 0 ? @getimagesize($path) : false;

        if ($info === false || ! in_array($info[2], self::ALLOWED_IMAGE_TYPES, true)) {
            throw new ImageFetchException(__('import_process.fetch.not_image'));
        }
    }
}
