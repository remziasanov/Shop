<?php

declare(strict_types=1);

namespace App\Services\System;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Scheduler heartbeat (AD-11, D-005): a timestamp file, independent of the cache driver.
 */
class Heartbeat
{
    public function path(): string
    {
        $configured = config('shop.heartbeat_path');

        return is_string($configured) && $configured !== '' ? $configured : storage_path('app/heartbeat');
    }

    public function touch(): void
    {
        $path = $this->path();

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        file_put_contents($path, CarbonImmutable::now()->toIso8601String(), LOCK_EX);
    }

    /** Facts about the CLI PHP (the one cron runs), next to the heartbeat file. */
    public function cliFactsPath(): string
    {
        return $this->path().'.cli.json';
    }

    /**
     * Records what the cron PHP can do, so the web «Система» page may report it (web PHP often lacks pcntl on purpose).
     */
    public function recordCliFacts(): void
    {
        $path = $this->cliFactsPath();

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        file_put_contents($path, json_encode(['pcntl' => EnvironmentChecker::pcntlUsable()], JSON_THROW_ON_ERROR), LOCK_EX);
    }

    /**
     * A recorded CLI fact; null when there is no record yet or the file is unreadable or garbled.
     */
    public function cliFact(string $key): ?bool
    {
        $path = $this->cliFactsPath();

        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($path), true);
        $value = is_array($data) ? ($data[$key] ?? null) : null;

        return is_bool($value) ? $value : null;
    }

    public function lastRun(): ?CarbonImmutable
    {
        $path = $this->path();

        if (! is_file($path)) {
            return null;
        }

        try {
            $raw = trim((string) file_get_contents($path));

            return $raw === '' ? null : CarbonImmutable::parse($raw);
        } catch (Throwable) {
            return null;
        }
    }

    public function isStale(int $minutes = 5): bool
    {
        $last = $this->lastRun();

        return $last === null || $last->lt(CarbonImmutable::now()->subMinutes($minutes));
    }
}
