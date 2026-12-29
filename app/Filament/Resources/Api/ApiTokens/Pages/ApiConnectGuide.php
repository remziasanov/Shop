<?php

declare(strict_types=1);

namespace App\Filament\Resources\Api\ApiTokens\Pages;

use App\Filament\Resources\Api\ApiTokens\ApiTokenResource;
use App\Services\Integrations\Api\ApiAuthenticator;
use App\Services\Integrations\Api\ApiIdempotency;
use App\Services\Integrations\Api\ApiWriteBudget;
use App\Services\Integrations\Api\ApiWrites;
use App\Settings\IntegrationSettings;
use Filament\Resources\Pages\Page;

/**
 * API-13: «Как подключить», a curl example for every address of version 1. The token is always a placeholder.
 */
class ApiConnectGuide extends Page
{
    public const PLACEHOLDER = 'shp_…';

    protected static string $resource = ApiTokenResource::class;

    protected string $view = 'filament.pages.api-guide';

    public function getTitle(): string
    {
        return __('integrations.api.guide.title');
    }

    public function baseUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1';
    }

    /**
     * @return array{read: int, write: int, rows: int, body_kb: int, seconds: int, key: int, failures: int, block_minutes: int}
     */
    public function limits(): array
    {
        $read = app(IntegrationSettings::class)->api_rate_per_minute;

        return [
            'read' => $read,
            'write' => max(1, intdiv($read, 2)),
            'rows' => ApiWrites::MAX_ROWS,
            'body_kb' => intdiv(ApiAuthenticator::MAX_BODY_BYTES, 1024),
            'seconds' => intdiv(app(ApiWriteBudget::class)->milliseconds, 1000),
            'key' => ApiIdempotency::MAX_KEY,
            'failures' => ApiAuthenticator::FAILURES_PER_MINUTE,
            'block_minutes' => intdiv(ApiAuthenticator::BLOCK_SECONDS, 60),
        ];
    }

    /**
     * One example per route of `routes/api.php`.
     *
     * @return list<array{title: string, curl: string}>
     */
    public function examples(): array
    {
        $base = $this->baseUrl();
        $auth = '-H "Authorization: Bearer '.self::PLACEHOLDER.'"';
        $write = fn (string $path, string $body): string => 'curl -X PUT '.$auth." \\\n  -H \"Content-Type: application/json\" -H \"Idempotency-Key: 2027-03-01-1\" \\\n  -d '".$body."' \\\n  \"".$base.$path.'"';
        $read = fn (string $path): string => 'curl '.$auth." \\\n  \"".$base.$path.'"';

        return [
            ['title' => __('integrations.api.guide.routes.ping'), 'curl' => $read('/ping')],
            ['title' => __('integrations.api.guide.routes.orders'), 'curl' => $read('/orders?updated_since=2027-03-01T00:00:00Z&limit=50')],
            ['title' => __('integrations.api.guide.routes.orders_export'), 'curl' => 'curl '.$auth." -D headers.txt -o orders.xml \\\n  \"".$base.'/orders/export?format=commerceml&since=2027-03-01T00:00:00Z"'],
            ['title' => __('integrations.api.guide.routes.order'), 'curl' => $read('/orders/Z-00042')],
            ['title' => __('integrations.api.guide.routes.stock_read'), 'curl' => $read('/stock?sku=CUP-1,CUP-2')],
            ['title' => __('integrations.api.guide.routes.stock_write'), 'curl' => $write('/stock', '{"items":[{"sku":"CUP-1","stock":12}]}')],
            ['title' => __('integrations.api.guide.routes.prices_read'), 'curl' => $read('/prices?limit=100')],
            ['title' => __('integrations.api.guide.routes.prices_write'), 'curl' => $write('/prices', '{"items":[{"sku":"CUP-1","price":"1234.50"}]}')],
        ];
    }
}
