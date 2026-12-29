<?php

declare(strict_types=1);

namespace App\Services\Integrations\Api;

use App\Enums\ApiJournalMode;
use App\Models\ApiRequest;
use App\Models\ApiToken;
use App\Services\Users\StaffSignInJournal;
use App\Settings\IntegrationSettings;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * API-12: one line per request, by `api_journal` (writes and errors, or everything). Route names and counts only: no
 * bodies, tokens, SKUs or customer data. A request from a blocked address is not written (no query while blocked).
 * A line with status 400 and no token is «token in the address».
 */
final class ApiJournal
{
    public function record(Request $request, Response $response, int $startedNanoseconds): void
    {
        if ($request->attributes->get('api_blocked') === true) {
            return;
        }

        try {
            $settings = app(IntegrationSettings::class);
            $status = $response->getStatusCode();

            if ($settings->api_journal === ApiJournalMode::Writes && $request->isMethodSafe() && $status < 400) {
                return;
            }

            $token = $request->attributes->get('api_token');

            ApiRequest::query()->create([
                'api_token_id' => $token instanceof ApiToken ? $token->id : null,
                'method' => substr($request->getMethod(), 0, 8),
                'route' => $request->route()?->getName(),
                'status' => $status,
                'items' => $request->attributes->get('api_items'),
                'changed' => $request->attributes->get('api_changed'),
                'duration_ms' => intdiv(hrtime(true) - $startedNanoseconds, 1_000_000),
                'ip' => StaffSignInJournal::maskIp($request->ip(), $settings->api_ip_mode),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            // The journal never breaks the answer.
            report($e);
        }
    }
}
