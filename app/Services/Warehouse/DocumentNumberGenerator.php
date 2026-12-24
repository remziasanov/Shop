<?php

declare(strict_types=1);

namespace App\Services\Warehouse;

use App\Enums\StockDocumentType;
use App\Models\DocumentSequence;
use App\Services\Orders\OrderNumberGenerator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Numbers of warehouse documents (RC-02, IV-02, RT-03): «ПР-000001», «ИН-000001», «ВЗ-000001». The counter lives in
 * `document_sequences` and is incremented under `lockForUpdate()`, as {@see OrderNumberGenerator}
 * does for requests. Call it inside the transaction that creates the document, so a rolled back document does not burn
 * a number; without one it opens its own. A number is never given twice.
 */
final class DocumentNumberGenerator
{
    private const PREFIXES = [
        'receipt' => 'ПР',
        'stocktake' => 'ИН',
        'return' => 'ВЗ',
    ];

    public function next(StockDocumentType $type): string
    {
        $prefix = self::PREFIXES[$type->value] ?? throw new InvalidArgumentException("No document numbers for '{$type->value}'.");

        $number = DB::transaction(function () use ($type): int {
            // The rows are seeded by a migration: a plain locking read and update (no INSERT IGNORE, D-053).
            $sequence = DocumentSequence::query()->where('type', $type->value)->lockForUpdate()->first();

            if ($sequence === null) {
                if (DB::transactionLevel() > 1) {
                    throw new RuntimeException("Document number sequence '{$type->value}' is missing; run the migrations.");
                }

                DB::table('document_sequences')->insertOrIgnore(['type' => $type->value, 'last_number' => 0]);
                $sequence = DocumentSequence::query()->where('type', $type->value)->lockForUpdate()->firstOrFail();
            }

            $sequence->forceFill(['last_number' => $sequence->last_number + 1])->save();

            return $sequence->last_number;
        });

        return $prefix.'-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }
}
