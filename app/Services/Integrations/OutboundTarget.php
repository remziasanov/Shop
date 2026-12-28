<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use SensitiveParameter;

/**
 * A checked address: the request must go to `url` and be pinned to `ip`.
 */
final readonly class OutboundTarget
{
    public function __construct(
        #[SensitiveParameter] public string $url,
        public string $host,
        public int $port,
        public ?string $ip,
        public bool $literal,
    ) {}

    /**
     * The connection pin (CURLOPT_RESOLVE): curl connects to the checked address, so a DNS answer that changes between
     * the check and the connect (rebinding) has no effect. Never used through a proxy, which would resolve itself.
     *
     * @return array<int, mixed>
     */
    public function curlOptions(): array
    {
        // No CURLOPT_PROXY here: Guzzle rejects it in the `curl` option; `'proxy' => ''` disables every proxy.
        if ($this->literal || $this->ip === null) {
            return [];
        }

        $ip = str_contains($this->ip, ':') ? '['.$this->ip.']' : $this->ip;

        return [CURLOPT_RESOLVE => [$this->host.':'.$this->port.':'.$ip]];
    }

    /**
     * Options of `Http::withOptions()` for a request to a checked address: pinned, no proxy from the environment, the
     * certificate verified, no redirects followed by the client (a redirect target must be checked again).
     *
     * @return array<string, mixed>
     */
    public function httpOptions(): array
    {
        return ['proxy' => '', 'verify' => true, 'allow_redirects' => false, 'curl' => $this->curlOptions()];
    }
}
