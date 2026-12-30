<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\ExchangeFileException;
use App\Models\Order;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use XMLWriter;

/**
 * IX-08: «Заказ товара» documents of CommerceML 2.08, written as a stream: one document in memory at a time. Element and
 * requisite names are those of the format. Money is a string with two decimals.
 *
 * @phpstan-import-type Line from ExchangeOrdersAmounts
 */
final class CommerceMlOrdersWriter
{
    public const VERSION = '2.08';

    public const DELIVERY_ID = 'ORDER_DELIVERY';

    public function __construct(private readonly ExchangeOrdersAmounts $amounts) {}

    /**
     * @param  iterable<Collection<int, Order>>  $chunks  with `items.components`
     * @param  bool  $fullTotal  the document sum holds the certificate
     * @return int number of documents
     */
    public function write(iterable $chunks, string $path, bool $contacts, bool $parts, bool $fullTotal = false): int
    {
        $handle = @fopen($path, 'wb');

        if ($handle === false) {
            throw new ExchangeFileException('folder');
        }

        $documents = 0;

        try {
            $this->put($handle, '<?xml version="1.0" encoding="UTF-8"?>'."\n"
                .'<КоммерческаяИнформация ВерсияСхемы="'.self::VERSION.'" ДатаФормирования="'.now()->format('Y-m-d\TH:i:s').'">'."\n");

            foreach ($chunks as $orders) {
                foreach ($orders as $order) {
                    $this->put($handle, $this->document($order, $contacts, $parts, $fullTotal));
                    $documents++;
                }
            }

            $this->put($handle, '</КоммерческаяИнформация>'."\n");
        } finally {
            fclose($handle);
        }

        return $documents;
    }

    private function document(Order $order, bool $contacts, bool $parts, bool $fullTotal): string
    {
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->setIndent(true);
        $deleted = $order->trashed();
        $amounts = $deleted ? ['lines' => [], 'total' => 0] : $this->amounts->lines($order, $parts, $fullTotal);

        $xml->startElement('Документ');
        $this->text($xml, 'Ид', (string) $order->uuid);
        $this->text($xml, 'Номер', $order->number);
        $this->text($xml, 'Дата', (string) $order->created_at?->format('Y-m-d'));
        $this->text($xml, 'Время', (string) $order->created_at?->format('H:i:s'));
        $this->text($xml, 'ХозОперация', 'Заказ товара');
        $this->text($xml, 'Роль', 'Продавец');
        $this->text($xml, 'Валюта', 'RUB');
        $this->text($xml, 'Курс', '1');
        $this->text($xml, 'Сумма', Money::toRubles($amounts['total']));
        // A deleted request carries no data of the buyer.
        $this->counterparty($xml, $order, $contacts && ! $deleted);

        if (! $deleted) {
            $xml->startElement('Товары');

            foreach ($amounts['lines'] as $line) {
                $this->line($xml, $line);
            }

            $xml->endElement();
        }

        $this->requisites($xml, $this->requisitesOf($order, $deleted));
        $xml->endElement();

        return $xml->outputMemory();
    }

    private function counterparty(XMLWriter $xml, Order $order, bool $contacts): void
    {
        $xml->startElement('Контрагенты');
        $xml->startElement('Контрагент');
        $company = $contacts && is_array($order->payer_snapshot) && is_array($order->payer_snapshot['company'] ?? null) ? $order->payer_snapshot['company'] : null;
        $name = $contacts ? (string) ($company['name'] ?? $order->customer_name) : '';
        $name = $name === '' ? __('integrations.exchange.orders.retail_buyer') : $name;

        $this->text($xml, 'Наименование', $name);
        $this->text($xml, 'Роль', 'Покупатель');
        $this->text($xml, 'ПолноеНаименование', $name);

        if ($contacts) {
            if ($company !== null) {
                $this->text($xml, 'ОфициальноеНаименование', $name);

                foreach (['inn' => 'ИНН', 'kpp' => 'КПП', 'ogrn' => 'ОГРН'] as $key => $element) {
                    if (filled($company[$key] ?? null)) {
                        $this->text($xml, $element, (string) $company[$key]);
                    }
                }

                $this->address($xml, 'ЮридическийАдрес', (string) ($company['legal_address'] ?? ''));
            }

            $this->address($xml, 'АдресРегистрации', (string) $order->delivery_address);
            $items = array_filter([
                'ТелефонРабочий' => (string) $order->customer_phone,
                'Почта' => (string) $order->customer_email,
            ], fn (string $value): bool => $value !== '');

            if ($items !== []) {
                $xml->startElement('Контакты');

                foreach ($items as $type => $value) {
                    $xml->startElement('Контакт');
                    $this->text($xml, 'Тип', $type);
                    $this->text($xml, 'Значение', $value);
                    $xml->endElement();
                }

                $xml->endElement();
            }

            if ($company !== null && (string) $order->customer_name !== '') {
                $xml->startElement('Представители');
                $xml->startElement('Представитель');
                $xml->startElement('Контрагент');
                $this->text($xml, 'Отношение', 'Контактное лицо');
                $this->text($xml, 'Наименование', (string) $order->customer_name);
                $xml->endElement();
                $xml->endElement();
                $xml->endElement();
            }
        }

        $xml->endElement();
        $xml->endElement();
    }

    private function address(XMLWriter $xml, string $element, string $value): void
    {
        if ($value === '') {
            return;
        }

        $xml->startElement($element);
        $this->text($xml, 'Представление', $value);
        $xml->endElement();
    }

    /**
     * @param  Line  $line
     */
    private function line(XMLWriter $xml, array $line): void
    {
        $xml->startElement('Товар');

        if ($line['service']) {
            $this->text($xml, 'Ид', self::DELIVERY_ID);
        } else {
            $this->text($xml, 'Ид', $line['sku']);
            $this->text($xml, 'Артикул', $line['sku']);
        }

        $this->text($xml, 'Наименование', $line['name']);

        if ($line['unit'] !== '') {
            $this->text($xml, 'БазоваяЕдиница', $line['unit']);
        }

        $this->text($xml, 'ЦенаЗаЕдиницу', Money::toRubles($line['price']));
        $this->text($xml, 'Количество', (string) $line['qty']);
        $this->text($xml, 'Сумма', Money::toRubles($line['total']));

        $discounts = array_filter([
            __('integrations.exchange.orders.discount') => $line['discount'],
            __('integrations.exchange.orders.certificate') => $line['certificate'],
        ], fn (int $amount): bool => $amount > 0);

        if ($discounts !== []) {
            $xml->startElement('Скидки');

            foreach ($discounts as $name => $amount) {
                $xml->startElement('Скидка');
                $this->text($xml, 'Наименование', $name);
                $this->text($xml, 'Сумма', Money::toRubles($amount));
                $this->text($xml, 'УчтеноВСумме', 'true');
                $xml->endElement();
            }

            $xml->endElement();
        }

        $this->requisites($xml, ['ТипНоменклатуры' => $line['service'] ? 'Услуга' : 'Товар']);
        $xml->endElement();
    }

    /**
     * @return array<string, string>
     */
    private function requisitesOf(Order $order, bool $deleted): array
    {
        $certificate = Money::fromRubles($order->certificate_amount ?? '0');

        return [
            'Статус заказа' => $deleted ? __('integrations.exchange.orders.deleted') : $order->status->label($order->type),
            'Способ оплаты' => (string) $order->payment_method,
            'Способ доставки' => (string) $order->delivery_method,
            'Заказ оплачен' => $order->payment_status === PaymentStatus::Paid ? 'true' : 'false',
            'Дата оплаты' => (string) $order->paid_at?->format('Y-m-d\TH:i:s'),
            'Отменён' => in_array($order->status, [OrderStatus::Cancelled, OrderStatus::Expired], true) ? 'true' : 'false',
            ...($deleted ? ['ПометкаУдаления' => 'true'] : []),
            ...(! $deleted && $certificate > 0 ? ['Оплачено сертификатом' => Money::toRubles($certificate)] : []),
        ];
    }

    /**
     * @param  array<string, string>  $values
     */
    private function requisites(XMLWriter $xml, array $values): void
    {
        $xml->startElement('ЗначенияРеквизитов');

        foreach ($values as $name => $value) {
            $xml->startElement('ЗначениеРеквизита');
            $this->text($xml, 'Наименование', $name);
            $this->text($xml, 'Значение', $value);
            $xml->endElement();
        }

        $xml->endElement();
    }

    private function text(XMLWriter $xml, string $name, string $value): void
    {
        // Characters XML 1.0 cannot hold would make the whole file unreadable.
        $clean = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($value, 'UTF-8')) ?? '';
        $xml->writeElement($name, $clean);
    }

    /**
     * @param  resource  $handle
     */
    private function put($handle, string $data): void
    {
        if (fwrite($handle, $data) !== strlen($data)) {
            throw new ExchangeFileException('folder');
        }
    }
}
