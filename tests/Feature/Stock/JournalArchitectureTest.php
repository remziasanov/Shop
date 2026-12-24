<?php

declare(strict_types=1);

use App\Enums\StockMovementReason;
use App\Services\Stock\StockService;
use Illuminate\Support\Facades\File;

/*
 * SJ-08: the journal is complete only while nothing else writes `stock_qty` / `reserved_qty`.
 */

/** Files allowed to write the two columns: the service and the card aggregate. */
const STOCK_WRITERS = ['Services/Stock/StockService.php', 'Services/Variants/VariantAggregator.php'];

/**
 * Lines that write the columns: a property assignment, increment / decrement / setAttribute, or a write method given
 * an array with the key. Comments are dropped first.
 *
 * @return list<string> "file: statement"
 */
function stockColumnWrites(): array
{
    $patterns = [
        '/->\s*(?:stock_qty|reserved_qty)\s*(?:=(?![=>])|\+=|-=|\+\+|--)/',
        '/\b(?:increment|decrement|setAttribute|setRawAttribute)\s*\(\s*[\'"](?:stock_qty|reserved_qty)[\'"]/',
        '/(?:->|::)(?:update|updateQuietly|forceFill|forceCreate|insert|upsert|updateOrCreate|updateOrInsert)\s*\(\s*\[[^;]*?[\'"](?:stock_qty|reserved_qty)[\'"]\s*=>/s',
    ];
    $found = [];

    foreach (File::allFiles(app_path()) as $file) {
        $path = str_replace('\\', '/', $file->getRelativePathname());

        if ($file->getExtension() !== 'php' || in_array($path, STOCK_WRITERS, true)) {
            continue;
        }

        $code = '';

        foreach (PhpToken::tokenize($file->getContents()) as $token) {
            if (! $token->is([T_COMMENT, T_DOC_COMMENT])) {
                $code .= $token->text;
            }
        }

        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $code, $matches);

            foreach ($matches[0] as $match) {
                $found[] = $path.': '.preg_replace('/\s+/', ' ', $match);
            }
        }
    }

    return $found;
}

it('writes the stock columns only in StockService and VariantAggregator (SJ-08)', function (): void {
    // VariantService::enable() only mirrors the aggregate on the caller's instance (syncOriginalAttributes, no write).
    $inMemory = ['Services/Variants/VariantService.php: ->stock_qty =', 'Services/Variants/VariantService.php: ->reserved_qty ='];

    expect(array_values(array_diff(stockColumnWrites(), $inMemory)))->toBe([]);
});

it('has a reason for every public method of StockService that changes stock (SJ-04)', function (): void {
    $reasons = [
        'setStock' => StockMovementReason::Manual,
        'clearReservedOfCard' => StockMovementReason::VariantsChanged,
        'recordVariantsEnabled' => StockMovementReason::VariantsChanged,
        'adjust' => StockMovementReason::Adjustment,
        'receive' => StockMovementReason::Receiving,
        'withdraw' => StockMovementReason::ReceivingCancelled,
        'applyDeltas' => StockMovementReason::Stocktaking,
        'deductForOrder' => StockMovementReason::OrderCreated,
        'returnForOrder' => StockMovementReason::OrderCancelled,
        'holdForReservation' => StockMovementReason::ReservationHeld,
        'releaseReservation' => StockMovementReason::ReservationReleased,
        'completeReservation' => StockMovementReason::ReservationCompleted,
        'settleForDeletion' => StockMovementReason::OrderDeleted,
        'applyItemChanges' => StockMovementReason::OrderEdited,
    ];
    $readOnly = ['__construct', 'trackingEnabled', 'available', 'previewItemChanges'];
    $public = array_map(fn (ReflectionMethod $method): string => $method->getName(), (new ReflectionClass(StockService::class))->getMethods(ReflectionMethod::IS_PUBLIC));

    expect(array_values(array_diff($public, $readOnly)))->toEqualCanonicalizing(array_keys($reasons));

    $source = File::get(app_path('Services/Stock/StockService.php'));

    foreach ($reasons as $reason) {
        expect($source)->toContain('StockMovementReason::'.$reason->name);
    }
});
