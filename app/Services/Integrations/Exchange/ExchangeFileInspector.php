<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Enums\ExchangeFormat;
use App\Exceptions\ExchangeFileException;
use App\Settings\IntegrationSettings;
use ZipArchive;

/**
 * IX-03: the format of a file is told by its content, never by a Content-Type or an extension. An .xlsx is a ZIP, so its
 * archive is checked before anything reads it: the entries, the unpacked size and the compression ratio.
 */
final class ExchangeFileInspector
{
    public const MAX_ENTRIES = 50;

    public const MAX_RATIO = 100;

    private const SAMPLE = 65536;

    /**
     * @param  int|null  $maxUnpackedBytes  null: the limit of the exchange settings (QO-03 passes its own)
     *
     * @throws ExchangeFileException
     */
    public function assert(string $path, ExchangeFormat $format, ?int $maxUnpackedBytes = null): void
    {
        $handle = fopen($path, 'rb');
        $sample = $handle === false ? '' : (string) fread($handle, self::SAMPLE);

        if ($handle !== false) {
            fclose($handle);
        }

        $isZip = str_starts_with($sample, "PK\x03\x04") || str_starts_with($sample, "PK\x05\x06");

        match ($format) {
            ExchangeFormat::Xlsx => $isZip ? $this->assertArchive($path, $maxUnpackedBytes) : throw new ExchangeFileException('wrong_format'),
            ExchangeFormat::Csv => $this->assertText($sample, $isZip),
            ExchangeFormat::CommerceMl => str_starts_with($this->trimmed($sample), '<') ? null : throw new ExchangeFileException('wrong_format'),
        };
    }

    /**
     * An uploaded table that may be a .xlsx or a CSV, told apart by its content (QO-03, NF-177).
     *
     * @throws ExchangeFileException
     */
    public function assertTable(string $path, int $maxUnpackedBytes): void
    {
        $magic = (string) file_get_contents($path, false, null, 0, 4);
        $isZip = str_starts_with($magic, "PK\x03\x04") || str_starts_with($magic, "PK\x05\x06");

        $this->assert($path, $isZip ? ExchangeFormat::Xlsx : ExchangeFormat::Csv, $maxUnpackedBytes);
    }

    private function assertText(string $sample, bool $isZip): void
    {
        $binary = $isZip || str_starts_with($sample, "\xD0\xCF\x11\xE0") || str_contains($sample, "\0");

        if ($binary || str_starts_with($this->trimmed($sample), '<')) {
            throw new ExchangeFileException('wrong_format');
        }
    }

    private function trimmed(string $sample): string
    {
        return ltrim(str_starts_with($sample, "\xEF\xBB\xBF") ? substr($sample, 3) : $sample);
    }

    private function assertArchive(string $path, ?int $maxUnpackedBytes): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new ExchangeFileException('not_a_table');
        }

        try {
            if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES) {
                throw new ExchangeFileException('not_a_table');
            }

            $max = $maxUnpackedBytes ?? app(IntegrationSettings::class)->exchange_max_unpacked_mb * 1024 * 1024;
            $total = 0;
            $workbook = false;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);

                if ($stat === false) {
                    throw new ExchangeFileException('not_a_table');
                }

                $name = (string) $stat['name'];
                $size = (int) $stat['size'];
                $packed = (int) $stat['comp_size'];
                $total += $size;
                $workbook = $workbook || $name === 'xl/workbook.xml';

                if (str_starts_with($name, '/') || str_contains($name, '\\') || in_array('..', explode('/', $name), true)
                    || $total > $max || $size > max($packed, 1) * self::MAX_RATIO) {
                    throw new ExchangeFileException('not_a_table');
                }
            }

            if (! $workbook) {
                throw new ExchangeFileException('not_a_table');
            }
        } finally {
            $zip->close();
        }
    }
}
