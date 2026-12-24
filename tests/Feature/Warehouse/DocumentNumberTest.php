<?php

declare(strict_types=1);

use App\Enums\StockDocumentType;
use App\Models\DocumentSequence;
use App\Services\Warehouse\DocumentNumberGenerator;
use Illuminate\Support\Facades\DB;

it('numbers each type on its own, six digits (RC-02, IV-02, RT-03)', function (): void {
    $numbers = app(DocumentNumberGenerator::class);

    expect($numbers->next(StockDocumentType::Receipt))->toBe('ПР-000001')
        ->and($numbers->next(StockDocumentType::Receipt))->toBe('ПР-000002')
        ->and($numbers->next(StockDocumentType::Stocktake))->toBe('ИН-000001')
        ->and($numbers->next(StockDocumentType::CustomerReturn))->toBe('ВЗ-000001')
        ->and(DocumentSequence::query()->where('type', 'receipt')->value('last_number'))->toBe(2);
});

it('does not burn a number of a rolled back document and refuses other types', function (): void {
    $numbers = app(DocumentNumberGenerator::class);

    try {
        DB::transaction(function () use ($numbers): void {
            $numbers->next(StockDocumentType::Receipt);

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    expect($numbers->next(StockDocumentType::Receipt))->toBe('ПР-000001')
        ->and(fn () => $numbers->next(StockDocumentType::Order))->toThrow(InvalidArgumentException::class);
});
