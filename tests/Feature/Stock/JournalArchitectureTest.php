<?php

declare(strict_types=1);

use App\Enums\StockMovementReason;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Stock\StockService;
use Illuminate\Support\Facades\File;

/*
 * SJ-08: the journal is complete only while nothing else writes `stock_qty` / `reserved_qty`.
 */

/** Files that are the writers: the service, the card aggregate and the «can be assembled» cache of bundles. */
const STOCK_WRITERS = ['Services/Stock/StockService.php', 'Services/Variants/VariantAggregator.php', 'Services/Bundles/BundleAggregator.php'];

/**
 * Every other line of app/ that names a stock column as an array key or writes it, with the reason it is no database
 * write. A new line fails the test until it is added here with its own reason.
 */
const STOCK_ALLOWED = [
    'Models/Product.php' => [
        '\'stock_qty\' => \'integer\',' => 'cast',
        '\'reserved_qty\' => \'integer\',' => 'cast',
    ],
    'Services/Bundles/BundleAvailability.php' => [
        '\'stock_qty\' => $quote->qty,' => 'live figure put on the loaded model, synced, never saved (BN-12)',
        '\'reserved_qty\' => 0,' => 'the same',
    ],
    'Models/ProductVariant.php' => [
        '\'stock_qty\' => \'integer\',' => 'cast',
        '\'reserved_qty\' => \'integer\',' => 'cast',
    ],
    'Filament/Resources/Products/Pages/EditProduct.php' => [
        '$this->data[\'stock_qty\'] = $product->stock_qty;' => 'refreshes the form field after a stock adjustment; the model is not written',
    ],
    'Services/Variants/VariantService.php' => [
        '$product->stock_qty = 0;' => 'mirrors the aggregate on the caller instance, then syncOriginalAttributes',
        '$product->reserved_qty = 0;' => 'mirrors the aggregate on the caller instance, then syncOriginalAttributes',
        '\'stock_qty\' => $card->stock_qty,' => 'data of create(), which writes it through StockService',
        '\'stock_qty\' => $source->stock_qty === null ? null : 0,' => 'data of create(), which writes it through StockService',
    ],
    'Services/Import/RowImporter.php' => [
        '$data[\'stock_qty\'] = $values[\'stock\'];' => 'data of VariantService, written through StockService',
        '$data[\'stock_qty\'] = $stock;' => 'data of VariantService::update()',
        '$data[\'stock_qty\'] = null;' => 'data of VariantService::update()',
    ],
    'Services/Demo/DemoWholesaleSeeder.php' => [
        '\'stock_qty\' => ($position * 3) % 11 === 0 ? 0 : 4 + ($position % 5) * 3,' => 'data of VariantService::create()',
    ],
    'Filament/Resources/Products/RelationManagers/VariantsRelationManager.php' => [
        '\'stock_qty\' => filled($data[\'stock_qty\'] ?? null) ? (int) $data[\'stock_qty\'] : null,' => 'data of VariantService::create()',
    ],
    'Filament/Resources/Products/Support/MapsProductFormData.php' => [
        '$this->data[\'stock_qty\'] = $product->stock_qty;' => 'state of the form field',
        '$this->data[\'stock_qty\'] = $submitted;' => 'state of the form field',
    ],
];

/**
 * Lines that name the columns as an array key or an array write, assign the property, pass the name to increment /
 * decrement / setAttribute, or set it in raw SQL. Comments are blanked first.
 *
 * @return array<string, list<string>> file => trimmed lines
 */
function stockColumnLines(): array
{
    $column = '(?:stock_qty|reserved_qty)';
    $patterns = [
        "/['\"]{$column}['\"]\s*=>/",
        "/\[\s*['\"]{$column}['\"]\s*\]\s*(?:=(?![=>])|\?\?=|\+=|-=|\+\+|--)/",
        "/->\s*\{?\s*['\"]?{$column}['\"]?\s*\}?\s*(?:=(?![=>])|\?\?=|\+=|-=|\+\+|--)/",
        "/\b(?:increment|decrement|incrementQuietly|decrementQuietly|setAttribute|setRawAttribute)\s*\(\s*['\"]{$column}['\"]/",
        "/\b{$column}\s*=\s*(?:{$column}|\?|:|\d|NULL|GREATEST|CASE)/i",
    ];
    $found = [];

    foreach (File::allFiles(app_path()) as $file) {
        $path = str_replace('\\', '/', $file->getRelativePathname());

        if ($file->getExtension() !== 'php' || in_array($path, STOCK_WRITERS, true)) {
            continue;
        }

        $code = '';

        foreach (PhpToken::tokenize($file->getContents()) as $token) {
            $code .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? str_repeat("\n", substr_count($token->text, "\n")) : $token->text;
        }

        foreach (explode("\n", $code) as $line) {
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $line) === 1) {
                    $found[$path][] = trim($line);

                    break;
                }
            }
        }
    }

    return $found;
}

it('writes the stock columns only in StockService and the two aggregates (SJ-08)', function (): void {
    $unexplained = [];

    foreach (stockColumnLines() as $path => $lines) {
        foreach ($lines as $line) {
            if (! isset(STOCK_ALLOWED[$path][$line])) {
                $unexplained[] = $path.': '.$line;
            }
        }
    }

    expect($unexplained)->toBe([]);
});

it('keeps the stock columns out of mass assignment (SJ-08)', function (): void {
    foreach ([new Product, new ProductVariant] as $model) {
        expect($model->getFillable())->not->toContain('stock_qty', 'reserved_qty');
    }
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

it('lets the bundle cache touch bundle rows only (SJ-08, BN-13)', function (): void {
    $source = File::get(app_path('Services/Bundles/BundleAggregator.php'));

    // Every write of the file goes through one query constrained to bundles.
    expect(substr_count($source, '->update('))->toBe(1)
        ->and($source)->toContain('DB::table(\'products\')->where(\'id\', $id)->where(\'kind\', ProductKind::Bundle->value)->update($wanted);');
});

it('writes compositions and their snapshots from their own services only (NF-147)', function (): void {
    $writes = fn (string $model): array => collect(File::allFiles(app_path()))
        ->filter(fn (SplFileInfo $file): bool => preg_match('/(new '.$model.'\\b|'.$model.'::query\\(\\)->(delete|insert|update|create|where[^;]*->(delete|update))|'.$model.'::(insert|create))/', $file->getContents()) === 1)
        ->map(fn (SplFileInfo $file): string => str_replace('\\', '/', $file->getRelativePathname()))
        ->values()
        ->all();

    // The preview builds rows in memory and never saves them.
    expect($writes('BundleItem'))->toEqualCanonicalizing(['Services/Bundles/BundleEditor.php', 'Services/Bundles/BundlePreview.php'])
        ->and(array_diff($writes('OrderItemComponent'), ['Services/Orders/OrderService.php', 'Services/Orders/EditorBundles.php', 'Services/Stock/StockService.php', 'Services/Returns/ReturnService.php']))->toBe([]);
});

it('never saves the composition rows of the preview', function (): void {
    expect(File::get(app_path('Services/Bundles/BundlePreview.php')))->not->toContain('->save(', '->delete(', '->insert(');
});
