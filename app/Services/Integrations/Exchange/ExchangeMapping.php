<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Models\ExchangeSource;
use App\Services\Import\ColumnMapper;
use App\Services\Import\HeaderNormalizer;

/**
 * IX-02: the saved mapping of a source applied to the headers of a new file by their names (nothing is guessed again).
 */
final class ExchangeMapping
{
    /**
     * @param  list<string|null>  $headers
     * @return array{mapping: array<int, string|null>, missing: list<string>, sku: bool} missing: headers of the saved
     *                                                                                   mapping the file lacks
     */
    public function apply(ExchangeSource $source, array $headers): array
    {
        $saved = $source->mapping ?? [];
        $known = $source->mapping_headers ?? [];
        $positions = [];

        foreach ($headers as $index => $header) {
            $positions[HeaderNormalizer::normalize((string) $header)] ??= $index;
        }

        $mapping = array_fill(0, count($headers), null);
        $missing = [];

        foreach ($saved as $column => $target) {
            if ($target === null || $target === '') {
                continue;
            }

            $header = (string) ($known[(int) $column] ?? '');
            $index = $positions[HeaderNormalizer::normalize($header)] ?? null;

            if ($index === null) {
                $missing[] = $header !== '' ? $header : ColumnMapper::fieldLabel((string) $target);

                continue;
            }

            $mapping[$index] = (string) $target;
        }

        return ['mapping' => $mapping, 'missing' => $missing, 'sku' => in_array('sku', $mapping, true)];
    }
}
