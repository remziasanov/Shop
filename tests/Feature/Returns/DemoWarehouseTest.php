<?php

declare(strict_types=1);

use App\Enums\StockDocumentStatus;
use App\Models\OrderReturn;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\Stocktake;
use App\Models\User;
use App\Settings\WarehouseSettings;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

it('creates the stage 29 demo data through the services without switching the section on, and removes it (NF-114)', function (): void {
    Storage::fake('public');
    Storage::fake('local');
    Mail::fake();
    User::factory()->admin()->create();

    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();
    app()->forgetInstance(WarehouseSettings::class);
    $settings = app(WarehouseSettings::class);

    expect([$settings->receiving_enabled, $settings->stocktaking_enabled, $settings->returns_enabled, $settings->low_stock_enabled, $settings->journal_enabled])
        ->toBe([false, false, false, false, false])
        ->and(StockReceipt::query()->where('status', StockDocumentStatus::Posted->value)->count())->toBe(2)
        ->and(StockReceipt::query()->where('status', StockDocumentStatus::Draft->value)->count())->toBe(1)
        ->and(Product::query()->whereNotNull('low_stock_threshold')->count())->toBe(5)
        ->and(Stocktake::query()->count())->toBe(1)
        ->and(Stocktake::query()->first()->items()->whereNotNull('counted_qty')->count())->toBeGreaterThan(0)
        ->and(OrderReturn::query()->where('status', StockDocumentStatus::Posted->value)->count())->toBe(2)
        ->and(OrderReturn::query()->where('status', StockDocumentStatus::Draft->value)->count())->toBe(1)
        ->and(StockMovement::query()->where('source_type', 'return')->count())->toBeGreaterThan(0)
        // RT-16: a shop that never switched returns on sees none of them in the reports.
        ->and($settings->returns_used_at)->toBeNull();
    Mail::assertNothingQueued();

    // A return of an order that is not a demo one stays, whatever its comment says.
    $own = OrderReturn::factory()->create(['reason_comment' => 'demo: проверка']);

    // A second run adds nothing; --fresh recreates the documents without leftovers.
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();
    expect(OrderReturn::query()->count())->toBe(4)->and(StockReceipt::query()->count())->toBe(3);

    $this->artisan('shop:demo', ['--no-images' => true, '--fresh' => true])->assertSuccessful();
    expect(OrderReturn::query()->find($own->id))->not->toBeNull()
        ->and(OrderReturn::query()->count())->toBe(4)->and(StockReceipt::query()->count())->toBe(3)->and(Stocktake::query()->count())->toBe(1)
        ->and(StockMovement::query()->where('source_type', 'receipt')->whereNotIn('source_id', StockReceipt::query()->pluck('id'))->count())->toBe(0);
});
