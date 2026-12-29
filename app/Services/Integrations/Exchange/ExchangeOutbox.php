<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Exceptions\ExchangeFileException;
use App\Settings\IntegrationSettings;
use Carbon\CarbonInterface;

/**
 * IX-09: `storage/app/exchange/out`, where the scheduled order export leaves its files for the SFTP of the hosting.
 * The newest `exchange_orders_keep` files stay.
 */
final class ExchangeOutbox
{
    private const PATTERN = '/\Aorders-(\d{8}-\d{4})(?:-(\d+))?\.(?:xml|xlsx)\z/';

    public function __construct(private readonly ExchangePaths $paths) {}

    /**
     * Copy a finished file in under the name of the moment. The file appears whole: it is renamed into place.
     */
    public function put(string $source, string $extension, CarbonInterface $at): string
    {
        $directory = $this->paths->ensure($this->paths->out());
        $base = 'orders-'.$at->format('Ymd-Hi');
        $name = $base.'.'.$extension;

        for ($i = 2; file_exists($directory.'/'.$name); $i++) {
            $name = $base.'-'.$i.'.'.$extension;
        }

        $temporary = $directory.'/.'.$name.'.part';

        if (! @copy($source, $temporary) || ! @rename($temporary, $directory.'/'.$name)) {
            @unlink($temporary);

            throw new ExchangeFileException('folder');
        }

        return $name;
    }

    public function prune(): void
    {
        $files = [];

        foreach (scandir($this->paths->out()) ?: [] as $name) {
            if (preg_match(self::PATTERN, $name, $match) === 1) {
                $files[$name] = [$match[1], (int) ($match[2] ?? 1)];
            }
        }

        uasort($files, fn (array $a, array $b): int => $b <=> $a);

        foreach (array_slice(array_keys($files), max(1, app(IntegrationSettings::class)->exchange_orders_keep)) as $name) {
            @unlink($this->paths->out().'/'.$name);
        }
    }

    public function prunable(): bool
    {
        return is_dir($this->paths->out());
    }
}
