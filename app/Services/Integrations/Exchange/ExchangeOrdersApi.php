<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Enums\ApiAbility;
use App\Enums\ExchangeOrdersFormat;
use App\Enums\ExchangeRunState;
use App\Models\ApiToken;
use App\Services\Integrations\Api\ApiCursor;
use App\Services\Integrations\Api\ApiException;
use App\Services\Integrations\Api\ApiQuery;
use App\Settings\IntegrationSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Factories\SettingsRepositoryFactory;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;
use Throwable;

/**
 * IX-09: `GET /api/v1/orders/export`, the order export as an answer: up to 200 requests, continued by `since`. The
 * position of the schedule is not touched; the requests of the file are marked as exported, and how far the receiver has
 * read is kept in `exchange_orders_api_cursor`, which never goes back.
 */
final class ExchangeOrdersApi
{
    public const LIMIT = 200;

    private const BUDGET_SECONDS = 7;

    public function __construct(
        private readonly ExchangeFeatures $features,
        private readonly ExchangeOrdersExports $exports,
        private readonly ExchangeOrdersBuilder $builder,
        private readonly ExchangeOrdersSelection $selection,
        private readonly ExchangeJournal $journal,
        private readonly ExchangePaths $paths,
    ) {}

    /**
     * @return array{body: string, format: ExchangeOrdersFormat, orders: int, next_since: string, more: bool}
     *
     * @throws ApiException
     */
    public function export(Request $request, ApiToken $token): array
    {
        if (! $this->features->ordersEnabled()) {
            throw new ApiException(404, 'not_found');
        }

        $format = $this->requestedFormat($request);
        $since = $this->since($request);
        $until = $this->selection->until();
        $contacts = in_array(ApiAbility::OrdersContacts->value, $token->abilities, true) && $this->exports->contacts();
        $startedAt = now();
        $path = $this->paths->temporary();

        try {
            $file = $this->builder->build($format, $path, $since, $until, $contacts, self::LIMIT, microtime(true) + self::BUDGET_SECONDS);
            $body = (string) file_get_contents($path);
        } catch (Throwable $e) {
            $this->journal->outbound(ExchangeRunState::Failed, $startedAt, 'integrations.exchange.orders.run.api_failed');

            throw $e;
        } finally {
            @unlink($path);
        }

        // HEAD gets no file, so nothing was handed over.
        if ($request->getMethod() === 'GET') {
            $this->exports->mark($file->ids);
            $this->journal->outbound(
                $file->ids === [] ? ExchangeRunState::Unchanged : ExchangeRunState::Done,
                $startedAt,
                'integrations.exchange.orders.run.api',
                null,
                strlen($body),
                count($file->ids),
            );
        }

        // With nothing to give, the next call starts at the end of this window (never earlier than asked).
        $next = $file->last ?? max($since ?? ['', 0], [$until->format('Y-m-d H:i:s'), 0]);

        if ($request->getMethod() === 'GET') {
            $this->advance(min($next, [$until->format('Y-m-d H:i:s'), PHP_INT_MAX]));
        }

        return ['body' => $body, 'format' => $format, 'orders' => count($file->ids), 'next_since' => ApiCursor::encode($next), 'more' => $file->more];
    }

    /**
     * @param  array{0: string, 1: int}  $position
     */
    private function advance(array $position): void
    {
        $repository = SettingsRepositoryFactory::create(IntegrationSettings::repository());
        $group = IntegrationSettings::group();

        // Only the two values of the position are written, under the lock of their rows: saving the settings object
        // would write the whole group and could undo what an administrator saved in the meantime.
        $moved = DB::transaction(function () use ($position, $repository, $group): bool {
            $rows = DB::table('settings')->where('group', $group)
                ->whereIn('name', ['exchange_orders_api_cursor', 'exchange_orders_api_read_at'])
                ->orderBy('name')->lockForUpdate()->pluck('payload', 'name');
            $current = json_decode((string) ($rows['exchange_orders_api_cursor'] ?? 'null'), true);

            if (is_array($current) && $current >= $position) {
                return false;
            }

            $repository->updatePropertiesPayload($group, [
                'exchange_orders_api_cursor' => $position,
                'exchange_orders_api_read_at' => now()->toIso8601String(),
            ]);

            return true;
        });

        if ($moved) {
            // As the package does after a save, the cached copy goes; the one of this request is read again.
            app(SettingsCacheFactory::class)->build(IntegrationSettings::repository())->clear();
            app(IntegrationSettings::class)->refresh();
        }
    }

    private function requestedFormat(Request $request): ExchangeOrdersFormat
    {
        $value = ApiQuery::string($request, 'format');

        if ($value === null) {
            return $this->exports->format();
        }

        return ExchangeOrdersFormat::tryFrom($value) ?? throw ApiException::invalid(['format' => 'value']);
    }

    /**
     * `since` is the `X-Next-Since` of an earlier answer or a date (ISO 8601).
     *
     * @return array{0: string, 1: int}|null
     */
    private function since(Request $request): ?array
    {
        $value = ApiQuery::string($request, 'since');

        if ($value === null) {
            return null;
        }

        $parts = ApiCursor::decode($value, 2);

        if ($parts !== null && preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $parts[0]) === 1 && preg_match('/\A\d{1,18}\z/', $parts[1]) === 1) {
            return [$parts[0], (int) $parts[1]];
        }

        $date = ApiQuery::date($request, 'since');

        return $date === null ? null : [$date->format('Y-m-d H:i:s'), 0];
    }
}
