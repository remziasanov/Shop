<?php

declare(strict_types=1);

namespace App\Services\Feeds;

use XMLWriter;

/**
 * One `<offer>` of the YML feed (FD-05, FD-06) and the text cleanup every value of the file goes through: characters that
 * XML 1.0 does not allow are removed before writing (XMLWriter escapes, but does not remove them).
 */
final class YmlOfferWriter
{
    public const NAME_LIMIT = 150;

    public const DESCRIPTION_LIMIT = 3000;

    public const MAX_PICTURES = 10;

    public const MAX_PARAMS = 30;

    /**
     * Valid UTF-8 without the characters XML 1.0 forbids, trimmed.
     */
    public static function clean(?string $text): string
    {
        $text = (string) $text;

        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = (string) mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }

        $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]+/u', '', $text) ?? '';

        return trim($text);
    }

    public static function limit(?string $text, int $limit): string
    {
        return trim(mb_substr(self::clean($text), 0, $limit));
    }

    /**
     * HTML of a description as plain text: tags become spaces, entities are decoded, runs of white space collapse.
     */
    public static function plain(?string $html, int $limit): string
    {
        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', (string) $html) ?? '';
        $text = strip_tags(preg_replace('/<[^>]*>/', ' $0 ', $text) ?? $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\s\x{00A0}]+/u', ' ', self::clean($text)) ?? '';

        return trim(mb_substr(trim($text), 0, $limit));
    }

    /**
     * @param  array{
     *     id: string, group_id: ?string, available: bool, name: string, vendor: string, vendorCode: string, barcode: ?string,
     *     url: string, price: string, oldprice: ?string, categoryId: int, pictures: list<string>, delivery: bool, pickup: bool,
     *     description: string, sales_notes: string, params: list<array{name: string, unit: ?string, value: string}>,
     *     adult: bool, age: ?int, weight?: string, dimensions?: string
     * }  $offer  texts are cleaned here; empty elements are not written
     */
    public function write(XMLWriter $writer, array $offer): void
    {
        $writer->startElement('offer');
        $writer->writeAttribute('id', $offer['id']);

        if ($offer['group_id'] !== null) {
            $writer->writeAttribute('group_id', $offer['group_id']);
        }

        $writer->writeAttribute('available', $offer['available'] ? 'true' : 'false');

        $this->element($writer, 'name', self::limit($offer['name'], self::NAME_LIMIT));
        $this->element($writer, 'vendor', self::clean($offer['vendor']));
        $this->element($writer, 'vendorCode', self::clean($offer['vendorCode']));
        $this->element($writer, 'barcode', (string) $offer['barcode']);
        $this->element($writer, 'url', $offer['url']);
        $this->element($writer, 'price', $offer['price']);
        $this->element($writer, 'oldprice', (string) $offer['oldprice']);
        $this->element($writer, 'currencyId', 'RUB');
        $this->element($writer, 'categoryId', (string) $offer['categoryId']);

        foreach (array_slice($offer['pictures'], 0, self::MAX_PICTURES) as $picture) {
            $this->element($writer, 'picture', $picture);
        }

        $this->element($writer, 'delivery', $offer['delivery'] ? 'true' : 'false');
        $this->element($writer, 'pickup', $offer['pickup'] ? 'true' : 'false');
        $this->element($writer, 'description', $offer['description']);
        $this->element($writer, 'sales_notes', self::clean($offer['sales_notes']));
        $this->element($writer, 'weight', $offer['weight'] ?? '');
        $this->element($writer, 'dimensions', $offer['dimensions'] ?? '');

        foreach ($offer['params'] as $param) {
            $name = self::clean($param['name']);
            $value = self::clean($param['value']);

            if ($name === '' || $value === '') {
                continue;
            }

            $writer->startElement('param');
            $writer->writeAttribute('name', $name);

            if ($param['unit'] !== null) {
                $writer->writeAttribute('unit', self::clean($param['unit']));
            }

            $writer->text($value);
            $writer->endElement();
        }

        if ($offer['adult']) {
            $this->element($writer, 'adult', 'true');
        }

        if ($offer['age'] !== null) {
            $writer->startElement('age');
            $writer->writeAttribute('unit', 'year');
            $writer->text((string) $offer['age']);
            $writer->endElement();
        }

        $writer->endElement();
    }

    private function element(XMLWriter $writer, string $name, string $value): void
    {
        if ($value !== '') {
            $writer->writeElement($name, $value);
        }
    }
}
