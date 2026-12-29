<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Enums\ProductKind;
use App\Enums\StatusChangeSource;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Models\Import;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Stock\StockContext;
use App\Services\Stock\StockService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * IX-06, `missing_units = zero`: after the rows of an automatic import, the units with stock that the file does not name
 * get zero, through StockService, in chunks inside the budget of the step.
 */
final class ExchangeZeroMissing
{
    private const CHUNK = 500;

    public function __construct(private readonly StockService $stock) {}

    public function applies(Import $import): bool
    {
        return (bool) ($import->analysis['exchange']['zero_missing'] ?? false);
    }

    /**
     * @return array{zeroed: int, done: bool} done false: out of time, call again (only units still in stock are taken)
     */
    public function run(Import $import, float $deadline): array
    {
        $named = $this->namedSkus($import);
        $zeroed = 0;

        // An empty file must never zero the whole shop.
        if ($named === []) {
            return ['zeroed' => 0, 'done' => true];
        }

        $context = new StockContext(
            reason: StockMovementReason::Import,
            actor: StatusChangeSource::Exchange,
            documentType: StockDocumentType::Import,
            documentId: $import->id,
            documentNumber: (string) $import->id,
            comment: __('integrations.exchange.journal_source', ['name' => (string) $import->exchangeSource?->name]),
        );
        $queries = [
            Product::query()->where('has_variants', false)->where('kind', '!=', ProductKind::Bundle->value),
            ProductVariant::query()->whereHas('product'),
        ];

        foreach ($queries as $query) {
            /** @var Builder<Product>|Builder<ProductVariant> $query */
            $done = $query->where('stock_qty', '>', 0)->chunkById(self::CHUNK, function (Collection $units) use ($named, $context, $deadline, &$zeroed): bool {
                foreach ($units as $unit) {
                    /** @var Product|ProductVariant $unit */
                    if (isset($named[mb_strtolower($unit->sku, 'UTF-8')])) {
                        continue;
                    }

                    if (microtime(true) >= $deadline) {
                        return false;
                    }

                    $this->stock->setStock($unit, 0, $context);
                    $zeroed++;
                }

                return true;
            });

            if (! $done) {
                return ['zeroed' => $zeroed, 'done' => false];
            }
        }

        return ['zeroed' => $zeroed, 'done' => true];
    }

    /**
     * @return array<string, true> lower-cased articles of every staged row
     */
    private function namedSkus(Import $import): array
    {
        $named = [];
        $path = $import->staging_path === null ? null : Storage::disk('local')->path($import->staging_path);
        $handle = $path !== null && is_file($path) ? fopen($path, 'rb') : false;

        if ($handle === false) {
            return [];
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $sku = mb_strtolower((string) (json_decode($line, true)['values']['sku'] ?? ''), 'UTF-8');

                if ($sku !== '') {
                    $named[$sku] = true;
                }
            }
        } finally {
            fclose($handle);
        }

        return $named;
    }
}
