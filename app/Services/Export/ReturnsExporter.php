<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Enums\StockDocumentStatus;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Services\Bundles\BundleFeatures;
use App\Services\Certificates\CertificateFeatures;
use App\Services\Returns\ReturnPresenter;
use App\Services\Returns\ReturnQuery;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;

/**
 * RT-23: the list of returns as .xlsx, one row per line plus one for a returned delivery price. No name or contacts of
 * the buyer. Text cells are written as strings, so a value starting with «=» is never a formula (NF-111).
 */
final class ReturnsExporter
{
    public const CHUNK = 200;

    /**
     * @param  array<string, mixed>  $params  see {@see ReturnQuery}
     */
    public function count(array $params): int
    {
        return OrderReturnItem::query()->whereIn('return_id', $this->query($params)->select('order_returns.id'))->count()
            + $this->query($params)->where('delivery_refund', '>', 0)->count();
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function export(array $params, string $path): int
    {
        $book = new XlsxBook($path);
        $rows = 0;
        // BN-45: the «Комплект» column only while bundles are on.
        $bundles = app(BundleFeatures::class)->enabled();
        // GC-23: «На сертификат» while certificates are on, or when the export holds such a return.
        $certificates = app(CertificateFeatures::class)->enabled() || $this->query($params)->where('order_returns.certificate_refund', '>', 0)->exists();

        try {
            $book->sheet(__('returns.export.sheet'), [1 => 14, 2 => 12, 3 => 12, 4 => 18, 5 => 44, 9 => 24, 11 => 30]);
            $book->header(array_map(
                fn (string $key): string => __('returns.export.columns.'.$key),
                ['number', 'date', 'order', 'sku', 'item', 'qty', 'disposition', 'amount', 'reason', 'status', 'money', ...($bundles ? ['bundle'] : []), ...($certificates ? ['certificate_refund'] : [])],
            ));

            $this->query($params)
                ->with(['order:id,number', 'items.orderItem', 'items.component', 'refundPayment'])
                ->chunkById(self::CHUNK, function ($returns) use ($book, &$rows, $bundles, $certificates): void {
                    /** @var iterable<OrderReturn> $returns */
                    foreach ($returns as $return) {
                        // The part on the certificate is shown once per return, on its first row.
                        $part = $certificates && (float) $return->certificate_refund > 0 ? $book->money(Money::fromRubles($return->certificate_refund)) : null;

                        foreach ($return->items as $item) {
                            $book->row([
                                ...$this->row($return, $item->articleText(), $item->titleText(), $item->qty, $item->disposition->label(), $item->amount, $book),
                                ...($bundles ? [$item->order_item_component_id === null ? '' : CustomerOrdersExporter::safeText((string) $item->orderItem?->sku)] : []),
                                ...($certificates ? [$part] : []),
                            ]);
                            $part = null;
                            $rows++;
                        }

                        if ($return->delivery_refund !== '0.00') {
                            $book->row([...$this->row($return, '', __('returns.export.delivery'), null, '', $return->delivery_refund, $book), ...($bundles ? [''] : []), ...($certificates ? [$part] : [])]);
                            $rows++;
                        }
                    }
                }, 'order_returns.id', 'id');
        } finally {
            $book->close();
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Builder<OrderReturn>
     */
    private function query(array $params): Builder
    {
        return ReturnQuery::apply(OrderReturn::query(), $params);
    }

    /**
     * @return list<mixed>
     */
    private function row(OrderReturn $return, string $sku, string $item, ?int $qty, string $disposition, string $amount, XlsxBook $book): array
    {
        return [
            $return->number,
            ($return->posted_at ?? $return->created_at)?->format('d.m.Y'),
            $return->order->number,
            CustomerOrdersExporter::safeText($sku),
            CustomerOrdersExporter::safeText($item),
            $qty,
            $disposition,
            $book->money(Money::fromRubles($amount)),
            $return->reason->label(),
            $return->status->label(),
            $return->status === StockDocumentStatus::Posted ? ReturnPresenter::refundState($return) : '',
        ];
    }
}
