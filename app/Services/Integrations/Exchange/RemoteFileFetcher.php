<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Exceptions\ExchangeFileException;
use App\Exceptions\OutboundUrlException;
use App\Services\Integrations\OutboundUrlGuard;
use App\Settings\IntegrationSettings;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use Throwable;

/**
 * The only place that downloads an exchange file (IX-03, NF-177). Every address, redirect targets included, is checked
 * by {@see OutboundUrlGuard} and the connection is pinned to the checked address; redirects are followed by hand, at
 * most {@see MAX_REDIRECTS}; the authorization header goes to the origin of the saved address only. The body is
 * streamed into a temporary file and never held in memory.
 */
final class RemoteFileFetcher
{
    public const MAX_REDIRECTS = 3;

    public const CONNECT_TIMEOUT = 5;

    /** The whole download with its redirects. */
    public const TIMEOUT = 25;

    public function __construct(
        private readonly OutboundUrlGuard $guard,
        private readonly ExchangePaths $paths,
    ) {}

    /**
     * @return ExchangeFile|null null when the server says the file did not change (304)
     *
     * @throws ExchangeFileException
     */
    public function fetch(
        #[SensitiveParameter] string $url,
        ?string $headerName = null,
        #[SensitiveParameter] ?string $headerValue = null,
        ?string $etag = null,
        ?string $lastModified = null,
    ): ?ExchangeFile {
        $limit = app(IntegrationSettings::class)->exchange_max_mb * 1024 * 1024;
        $deadline = microtime(true) + self::TIMEOUT;
        $origin = null;
        $path = $this->paths->temporary();
        $done = false;

        try {
            for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
                try {
                    $target = $this->guard->check($url);
                } catch (OutboundUrlException $e) {
                    throw new ExchangeFileException($hop === 0 ? 'address' : 'redirect_address');
                }

                $origin ??= [$target->host, $target->port];
                $headers = ['User-Agent' => 'ShopExchange/1', 'Accept-Encoding' => 'identity'];

                // The secret belongs to the saved address: another host, port or scheme (https only) never sees it.
                if ($headerName !== null && $headerValue !== null && $origin === [$target->host, $target->port]) {
                    $headers[$headerName] = $headerValue;
                }

                if ($etag !== null) {
                    $headers['If-None-Match'] = $etag;
                }

                if ($lastModified !== null) {
                    $headers['If-Modified-Since'] = $lastModified;
                }

                $left = $deadline - microtime(true);

                if ($left < 1) {
                    throw new ExchangeFileException('timeout');
                }

                $tooBig = false;
                @unlink($path);

                try {
                    $response = Http::withOptions($target->httpOptions() + [
                        'sink' => $path,
                        // A compressed answer would be larger on disk than what was counted.
                        'decode_content' => false,
                        'on_headers' => static function (ResponseInterface $answer) use ($limit, &$tooBig): void {
                            if ((int) $answer->getHeaderLine('Content-Length') > $limit) {
                                $tooBig = true;

                                throw new ExchangeFileException('too_big');
                            }
                        },
                        'progress' => static function (int $total, int $downloaded) use ($limit, &$tooBig): int {
                            $tooBig = $tooBig || $downloaded > $limit;

                            // A non-zero answer aborts the transfer.
                            return $tooBig ? 1 : 0;
                        },
                    ])
                        ->withHeaders($headers)
                        ->withoutRedirecting()
                        ->connectTimeout(self::CONNECT_TIMEOUT)
                        ->timeout((int) ceil($left))
                        ->get($target->url);
                } catch (Throwable $e) {
                    throw new ExchangeFileException(match (true) {
                        $tooBig => 'too_big',
                        str_contains($e->getMessage(), 'cURL error 28') => 'timeout',
                        default => 'unreachable',
                    });
                }

                $status = $response->status();

                if ($status === 304) {
                    return null;
                }

                if ($status >= 300 && $status < 400) {
                    $location = $response->header('Location');

                    if ($location === '') {
                        throw new ExchangeFileException('http_status');
                    }

                    try {
                        $url = (string) UriResolver::resolve(Utils::uriFor($target->url), Utils::uriFor($location));
                    } catch (Throwable) {
                        throw new ExchangeFileException('redirect_address');
                    }

                    continue;
                }

                if ($status !== 200) {
                    throw new ExchangeFileException('http_status');
                }

                $encoding = strtolower($response->header('Content-Encoding'));

                if ($encoding !== '' && $encoding !== 'identity') {
                    throw new ExchangeFileException('encoding');
                }

                clearstatcache(true, $path);
                $bytes = is_file($path) ? (int) filesize($path) : 0;

                if ($bytes > $limit || (int) $response->header('Content-Length') > $limit) {
                    throw new ExchangeFileException('too_big');
                }

                if ($bytes === 0) {
                    throw new ExchangeFileException('empty');
                }

                $done = true;

                return new ExchangeFile(
                    $path,
                    $bytes,
                    now(),
                    $this->shortHeader($response->header('ETag')),
                    $this->shortHeader($response->header('Last-Modified')),
                );
            }

            throw new ExchangeFileException('redirects');
        } finally {
            if (! $done) {
                @unlink($path);
            }
        }
    }

    /**
     * A value that is kept and sent back: printable ASCII that fits the column, else nothing.
     */
    private function shortHeader(string $value): ?string
    {
        return $value !== '' && strlen($value) <= 255 && preg_match('/^[\x20-\x7e]+$/', $value) === 1 ? $value : null;
    }
}
