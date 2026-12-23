<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Models\IndexNowUrl;
use App\Settings\GeneralSettings;
use App\Settings\MarketingSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;

/**
 * Sends queued addresses to IndexNow (FD-20, D-229): one POST of at most 500 URLs per run, at most 10 000 a day, no
 * retries inside a run and no redirects. The endpoint is config only. The pause and the last answer are stored in the
 * settings (a deploy clears the cache); only this class writes them.
 */
final class IndexNowClient
{
    public const BATCH = 500;

    public const DAILY_LIMIT = 10_000;

    public const MAX_ATTEMPTS = 5;

    public const PAUSE_HOURS = 24;

    public const CONNECT_TIMEOUT = 5;

    public const TIMEOUT = 10;

    /**
     * Why nothing may be sent now, or null.
     *
     * @return 'not_production'|'disabled'|'closed'|null
     */
    public function blockReason(): ?string
    {
        if (! app()->isProduction()) {
            return 'not_production';
        }

        $settings = app(MarketingSettings::class);

        if (! $settings->indexnow_enabled || blank($settings->indexnow_key)) {
            return 'disabled';
        }

        return app(GeneralSettings::class)->shop_open ? null : 'closed';
    }

    public function pausedUntil(): ?CarbonImmutable
    {
        $until = app(MarketingSettings::class)->indexnow_paused_until;

        if (blank($until)) {
            return null;
        }

        $until = CarbonImmutable::parse($until);

        return $until->isFuture() ? $until : null;
    }

    public function sentToday(): int
    {
        return IndexNowUrl::query()->where('sent_at', '>=', today())->count();
    }

    /**
     * One run of `shop:indexnow`.
     *
     * @return array{state: 'not_production'|'disabled'|'closed'|'paused'|'limit'|'empty'|'sent'|'retry'|'rejected', urls: int, code: ?int}
     */
    public function send(): array
    {
        $blocked = $this->blockReason() ?? ($this->pausedUntil() !== null ? 'paused' : null);

        if ($blocked !== null) {
            return ['state' => $blocked, 'urls' => 0, 'code' => null];
        }

        $room = self::DAILY_LIMIT - $this->sentToday();

        if ($room <= 0) {
            return ['state' => 'limit', 'urls' => 0, 'code' => null];
        }

        $rows = IndexNowUrl::query()
            ->where('is_queued', true)
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(min(self::BATCH, $room))
            ->get(['id', 'path']);

        if ($rows->isEmpty()) {
            return ['state' => 'empty', 'urls' => 0, 'code' => null];
        }

        $code = $this->post($rows->pluck('path')->all());
        $ids = $rows->modelKeys();
        $state = $this->record($code);

        if ($state === 'sent') {
            IndexNowUrl::query()->whereKey($ids)->update(['is_queued' => false, 'sent_at' => now(), 'attempts' => 0]);
        } elseif ($state === 'retry') {
            IndexNowUrl::query()->whereKey($ids)->increment('attempts');
            IndexNowUrl::query()->whereKey($ids)->where('attempts', '>=', self::MAX_ATTEMPTS)->delete();
        }

        Log::info('IndexNow: response', ['code' => $code, 'urls' => count($ids)]);

        return ['state' => $state, 'urls' => count($ids), 'code' => $code];
    }

    /**
     * «Проверить» (FD-21): the home page alone, the queue is not touched.
     *
     * @return array{state: 'not_production'|'disabled'|'closed'|'sent'|'retry'|'rejected', code: ?int}
     */
    public function check(): array
    {
        $blocked = $this->blockReason();

        if ($blocked !== null) {
            return ['state' => $blocked, 'code' => null];
        }

        $code = $this->post([route('home', [], false)]);
        $state = $this->record($code);
        Log::info('IndexNow: check', ['code' => $code, 'urls' => 1]);

        return ['state' => $state, 'code' => $code];
    }

    /**
     * @param  list<string>  $paths
     * @return int|null the HTTP status, null for a connection failure or a timeout
     */
    private function post(array $paths): ?int
    {
        $base = rtrim((string) config('app.url'), '/');
        $key = (string) app(MarketingSettings::class)->indexnow_key;

        try {
            return Http::asJson()
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::TIMEOUT)
                ->withoutRedirecting()
                ->post((string) config('shop.indexnow_endpoint'), [
                    'host' => (string) parse_url($base, PHP_URL_HOST),
                    'key' => $key,
                    'keyLocation' => $base.'/'.$key.'.txt',
                    'urlList' => array_map(fn (string $path): string => $base.$path, $paths),
                ])
                ->status();
        } catch (ConnectionException) {
            return null;
        }
    }

    /**
     * Stores the answer and returns what it means: 200 / 202 accepted, 400 / 403 / 422 rejected (pause for a day),
     * anything else (429, 5xx, a timeout) is tried again.
     *
     * @return 'sent'|'retry'|'rejected'
     */
    private function record(?int $code): string
    {
        $state = match ($code) {
            200, 202 => 'sent',
            400, 403, 422 => 'rejected',
            default => 'retry',
        };

        $values = [
            'indexnow_last_response_at' => now()->toIso8601String(),
            'indexnow_last_response_code' => $code,
        ];

        if ($state === 'sent') {
            $values['indexnow_paused_until'] = null;
        } elseif ($state === 'rejected') {
            $values['indexnow_paused_until'] = now()->addHours(self::PAUSE_HOURS)->toIso8601String();
        }

        $this->storeState($values);

        return $state;
    }

    /**
     * Writes only the runtime properties of the sender, past `Settings::save()`: that fires `SettingsSaved`, which drops
     * the menu and cart caches of the storefront, up to every ten minutes. Settings an admin saved meanwhile are read back,
     * not overwritten. The settings cache is forgotten rather than written: a copy written here could be older than a save
     * made a moment ago and would stay, the cache has no lifetime.
     *
     * @param  array<string, string|int|null>  $values
     */
    private function storeState(array $values): void
    {
        $settings = app(MarketingSettings::class);
        $settings->getRepository()->updatePropertiesPayload(MarketingSettings::group(), $values);
        $settings->refresh();
        // After refresh(), which may cache what it has read. There is no per-class forget: the other groups are reloaded too.
        app(SettingsCacheFactory::class)->build(MarketingSettings::repository())->clear();
    }
}
