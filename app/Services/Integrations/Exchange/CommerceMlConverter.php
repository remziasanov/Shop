<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Exceptions\ExchangeFileException;
use App\Settings\IntegrationSettings;
use Generator;
use XMLReader;

/**
 * IX-07: turns a CommerceML offers file (offers.xml, schema 2.05–2.10) into the CSV the import pipeline reads: one row
 * per «Предложение» with «Артикул», «Остаток» and one column per price type («Тип цены: …»), which the mapping step
 * assigns to the retail price or to a customer group.
 *
 * Safe XML (NF-177): the file is streamed with XMLReader, without network access and without entity substitution; a
 * DOCTYPE, a deep tree or a huge text node rejects the file.
 */
final class CommerceMlConverter
{
    private const MAX_DEPTH = 32;

    private const MAX_TEXT = 100_000;

    private const MAX_PRICE_TYPES = 50;

    private const ROOT = 'КоммерческаяИнформация';

    /**
     * @throws ExchangeFileException
     */
    public function convert(string $source, string $target): void
    {
        // The first pass learns the columns, the second writes the rows.
        $types = [];
        $hasStock = false;

        foreach ($this->read($source, $types) as $offer) {
            $hasStock = $hasStock || $offer['stock'] !== null;
        }

        $out = fopen($target, 'wb');

        if ($out === false) {
            throw new ExchangeFileException('folder');
        }

        try {
            $header = [__('integrations.exchange.commerceml.sku')];

            if ($hasStock) {
                $header[] = __('integrations.exchange.commerceml.stock');
            }

            $names = [];

            foreach ($types as $id => $type) {
                $name = __('integrations.exchange.commerceml.price', ['name' => $type['name']]);
                // Two types of one name get different columns.
                $names[$id] = in_array($name, $names, true) ? $name.' ('.(count($names) + 1).')' : $name;
            }

            fputcsv($out, [...$header, ...array_values($names)], ';', '"', '');

            $ignored = [];

            foreach ($this->read($source, $ignored) as $offer) {
                $row = [$offer['sku']];

                if ($hasStock) {
                    $row[] = $offer['stock'] ?? '';
                }

                foreach ($types as $id => $type) {
                    $price = $offer['prices'][$id] ?? null;

                    if ($price === null) {
                        $row[] = '';

                        continue;
                    }

                    $currency = $price['currency'] ?? $type['currency'];
                    // Another currency stays visible in the cell, so the row is refused with it in the report.
                    $row[] = $this->isRubles($currency) ? $price['value'] : $price['value'].' '.$currency;
                }

                fputcsv($out, $row, ';', '"', '');
            }
        } finally {
            fclose($out);
        }
    }

    private function isRubles(string $currency): bool
    {
        return in_array(mb_strtoupper(trim($currency, " \t.")), ['', 'RUB', 'RUR', 'РУБ', '643'], true);
    }

    /**
     * @param  array<string, array{name: string, currency: string}>  $types  filled while reading (they come first)
     * @return Generator<int, array{sku: string, stock: string|null, prices: array<string, array{value: string, currency: string|null}>}>
     *
     * @throws ExchangeFileException
     */
    private function read(string $path, array &$types): Generator
    {
        $maxRows = app(IntegrationSettings::class)->exchange_max_rows;
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader;

        try {
            // No LIBXML_NOENT and no LIBXML_DTDLOAD: entities are not substituted and nothing external is loaded.
            if (! $reader->open($path, null, LIBXML_NONET | LIBXML_COMPACT)) {
                throw new ExchangeFileException('xml');
            }

            $stack = [];
            $text = '';
            $offer = null;
            $type = null;
            $price = null;
            $stores = null;
            $rows = 0;
            $root = false;
            $package = false;

            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw new ExchangeFileException('doctype');
                }

                if ($reader->depth > self::MAX_DEPTH) {
                    throw new ExchangeFileException('xml');
                }

                if ($reader->nodeType === XMLReader::ELEMENT) {
                    $name = $reader->localName;
                    $empty = $reader->isEmptyElement;
                    $text = '';

                    if (! $root) {
                        $this->assertRoot($name, (string) $reader->getAttribute('ВерсияСхемы'));
                        $root = true;
                    }

                    $stack[] = $name;
                    $parent = $stack[count($stack) - 2] ?? '';

                    if ($name === 'ПакетПредложений') {
                        $package = true;
                    } elseif ($name === 'ТипЦены' && $parent === 'ТипыЦен') {
                        $type = ['id' => '', 'name' => '', 'currency' => ''];
                    } elseif ($name === 'Предложение' && $parent === 'Предложения') {
                        $offer = ['sku' => '', 'quantity' => null, 'prices' => []];
                        $stores = null;
                    } elseif ($offer !== null && $name === 'Цена' && $parent === 'Цены') {
                        $price = ['type' => '', 'value' => '', 'currency' => null];
                    } elseif ($offer !== null && $name === 'Склад') {
                        $quantity = $reader->getAttribute('КоличествоНаСкладе');

                        if ($quantity !== null) {
                            $stores = $this->add($stores, $quantity);
                        }
                    }

                    if (! $empty) {
                        continue;
                    }
                } elseif (in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                    $text .= $reader->value;

                    if (strlen($text) > self::MAX_TEXT) {
                        throw new ExchangeFileException('xml');
                    }

                    continue;
                } elseif ($reader->nodeType === XMLReader::ENTITY_REF) {
                    throw new ExchangeFileException('doctype');
                } elseif ($reader->nodeType !== XMLReader::END_ELEMENT) {
                    continue;
                }

                // The end of an element (or an empty one).
                $name = (string) array_pop($stack);
                $parent = $stack[count($stack) - 1] ?? '';
                $value = trim($text);
                $text = '';

                if ($type !== null) {
                    if ($parent === 'ТипЦены') {
                        $key = ['Ид' => 'id', 'Наименование' => 'name', 'Валюта' => 'currency'][$name] ?? null;

                        if ($key !== null) {
                            $type[$key] = $value;
                        }
                    } elseif ($name === 'ТипЦены') {
                        if ($type['id'] !== '' && count($types) < self::MAX_PRICE_TYPES) {
                            $types[$type['id']] = ['name' => mb_substr($type['name'] !== '' ? $type['name'] : $type['id'], 0, 100), 'currency' => $type['currency']];
                        }

                        $type = null;
                    }

                    continue;
                }

                if ($offer === null) {
                    continue;
                }

                if ($price !== null) {
                    if ($parent === 'Цена') {
                        $key = ['ИдТипаЦены' => 'type', 'ЦенаЗаЕдиницу' => 'value', 'Валюта' => 'currency'][$name] ?? null;

                        if ($key !== null) {
                            $price[$key] = $value;
                        }
                    } elseif ($name === 'Цена') {
                        if ($price['type'] !== '' && $price['value'] !== '') {
                            $offer['prices'][$price['type']] = ['value' => $price['value'], 'currency' => $price['currency']];
                        }

                        $price = null;
                    }

                    continue;
                }

                if ($name === 'Артикул' && $parent === 'Предложение') {
                    $offer['sku'] = $value;
                } elseif ($name === 'Количество' && ($parent === 'Предложение' || $parent === 'Остаток')) {
                    $offer['quantity'] = $value === '' ? $offer['quantity'] : $this->add($offer['quantity'], $value);
                } elseif ($name === 'Количество' && $parent === 'Склад' && $value !== '') {
                    $stores = $this->add($stores, $value);
                } elseif ($name === 'Предложение' && $parent === 'Предложения') {
                    if (++$rows > $maxRows) {
                        throw new ExchangeFileException('too_many_rows');
                    }

                    yield ['sku' => $offer['sku'], 'stock' => $this->whole($offer['quantity'] ?? $stores), 'prices' => $offer['prices']];

                    $offer = null;
                }
            }

            if (libxml_get_errors() !== [] || ! $root || $stack !== []) {
                throw new ExchangeFileException('xml');
            }

            if (! $package) {
                throw new ExchangeFileException('not_offers');
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function assertRoot(string $name, string $version): void
    {
        if ($name !== self::ROOT) {
            throw new ExchangeFileException('not_offers');
        }

        if (preg_match('/^2\.(0[5-9]|10)(\.\d+)?$/', $version) !== 1) {
            throw new ExchangeFileException('version');
        }
    }

    /**
     * The sum of quantities as a decimal string (no floats); a value that is not a number stays as it is and is
     * reported by the row checks.
     */
    private function add(?string $sum, string $value): string
    {
        $value = str_replace(',', '.', trim($value));

        if (preg_match('/^-?\d{1,12}(\.\d{1,6})?$/', $value) !== 1 || ! is_numeric($value)) {
            return $value;
        }

        if ($sum === null) {
            return $value;
        }

        return is_numeric($sum) ? bcadd($sum, $value, 6) : $sum;
    }

    /**
     * «5.000000» => «5»; a fraction or a negative number is left for the row checks to refuse.
     */
    private function whole(?string $value): ?string
    {
        if ($value === null || ! str_contains($value, '.')) {
            return $value;
        }

        return rtrim(rtrim($value, '0'), '.');
    }
}
