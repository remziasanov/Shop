<?php

declare(strict_types=1);

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Page;
use App\Models\PriceHistory;
use App\Models\PriceRule;
use App\Models\Product;
use App\Models\ProductPriceTier;
use App\Models\PromoCode;
use App\Models\PromoCodeBatch;
use App\Models\WholesaleApplication;
use App\Services\Access\CustomerGroupService;
use App\Services\Promo\PromoBatchService;
use App\Services\Promo\PromoCodeSaver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * CG-25: after a group is deleted no table keeps its id (foreign keys cascade / set null, the service and the observer
 * clean the rest); an order keeps the name snapshot.
 */
it('leaves no dangling reference to a deleted group (CG-25)', function (): void {
    $keep = CustomerGroup::factory()->create();
    $gone = CustomerGroup::factory()->create(['name' => 'Gone group']);
    $product = Product::factory()->create();

    $customer = Customer::factory()->create(['customer_group_id' => $gone->id]);
    $order = Order::factory()->create(['customer_group_id' => $gone->id, 'customer_group_name' => 'Gone group']);
    $application = WholesaleApplication::factory()->approved($gone)->create();
    $history = PriceHistory::factory()->create(['product_id' => $product->id, 'customer_group_id' => $gone->id]);
    ProductPriceTier::factory()->forGroup($gone)->forProduct($product)->create();
    DB::table('product_group_prices_final')->insert(['product_id' => $product->id, 'variant_key' => 0, 'customer_group_id' => $gone->id, 'final_price' => '90.00']);

    $rule = PriceRule::factory()->create();
    $rule->groups()->sync([$gone->id, $keep->id]);
    $promo = PromoCode::factory()->create();
    $promo->groups()->sync([$gone->id, $keep->id]);
    $page = Page::factory()->create(['visible_group_ids' => [$gone->id, $keep->id]]);
    $item = MenuItem::factory()->create(['visible_group_ids' => [$gone->id]]);

    app(CustomerGroupService::class)->delete($gone);

    $references = [
        'customers' => 'customer_group_id',
        'orders' => 'customer_group_id',
        'wholesale_applications' => 'decided_group_id',
        'price_history' => 'customer_group_id',
        'product_price_tiers' => 'customer_group_id',
        'product_group_prices_final' => 'customer_group_id',
        'price_rule_groups' => 'customer_group_id',
        'promo_code_groups' => 'customer_group_id',
        'customer_group_categories' => 'customer_group_id',
    ];

    foreach ($references as $table => $column) {
        expect(DB::table($table)->where($column, $gone->id)->exists())->toBeFalse("{$table}.{$column} still references the group");
    }

    expect($customer->fresh()->customer_group_id)->toBe(CustomerGroup::retail()->id)
        ->and($order->fresh()->customer_group_id)->toBeNull()
        ->and($order->fresh()->customer_group_name)->toBe('Gone group')
        ->and($application->fresh()->decided_group_id)->toBeNull()
        ->and($history->fresh()->customer_group_id)->toBeNull()
        ->and($rule->groups()->pluck('customer_groups.id')->all())->toBe([$keep->id])
        ->and($promo->groups()->pluck('customer_groups.id')->all())->toBe([$keep->id])
        ->and($page->fresh()->visible_group_ids)->toBe([$keep->id])
        ->and($item->fresh()->visible_group_ids)->toBe([]);
});

it('allows deleting the default wholesale group; nothing is preselected afterwards (CG-25)', function (): void {
    $group = CustomerGroup::factory()->create(['is_wholesale_default' => true]);
    CustomerGroup::query()->where('code', 'opt')->update(['is_wholesale_default' => false]);

    app(CustomerGroupService::class)->delete($group);

    expect(CustomerGroup::query()->where('is_wholesale_default', true)->exists())->toBeFalse();
});

it('removes a deleted group from promo batch templates, so the template still applies (CG-25)', function (): void {
    $keep = CustomerGroup::factory()->create();
    $gone = CustomerGroup::factory()->create();
    $only = CustomerGroup::factory()->create();
    $batch = PromoCodeBatch::factory()->create(['template' => ['type' => 'percent', 'value' => '10.00', 'group_ids' => [$gone->id, $keep->id]]]);
    $goneOnly = PromoCodeBatch::factory()->create(['template' => ['type' => 'percent', 'value' => '10.00', 'group_ids' => [$gone->id]]]);
    $other = PromoCodeBatch::factory()->create(['template' => ['type' => 'percent', 'value' => '10.00', 'group_ids' => [$only->id]]]);
    $code = PromoCode::factory()->create(['batch_id' => $batch->id]);
    $touched = $batch->fresh()->updated_at;
    $this->travel(10)->minutes();

    app(CustomerGroupService::class)->delete($gone);

    // Cleaning the template is not batch activity: updated_at (the stuck-batch check, TD-19) stays.
    expect($batch->fresh()->updated_at->equalTo($touched))->toBeTrue()
        ->and($batch->fresh()->template['group_ids'])->toBe([$keep->id])
        ->and($goneOnly->fresh()->template['group_ids'])->toBe([])
        ->and($other->fresh()->template['group_ids'])->toBe([$only->id]);

    app(PromoBatchService::class)->applyTemplate($batch);
    expect($code->groups()->pluck('customer_groups.id')->all())->toBe([$keep->id]);

    // An empty template falls back to «Гость» and «Розница».
    app(PromoBatchService::class)->applyTemplate($goneOnly);
    expect(app(PromoCodeSaver::class)->templateToState($goneOnly->fresh()->template)['group_ids'])->toBe(PromoCode::defaultGroupIds());
});

it('applies a template that still names a deleted group without a foreign key error (belt and braces)', function (): void {
    $keep = CustomerGroup::factory()->create();
    $batch = PromoCodeBatch::factory()->create(['template' => ['type' => 'percent', 'value' => '10.00', 'group_ids' => [987654, $keep->id]]]);
    $code = PromoCode::factory()->create(['batch_id' => $batch->id]);

    expect(app(PromoCodeSaver::class)->templateToState($batch->template)['group_ids'])->toBe([$keep->id]);

    app(PromoBatchService::class)->applyTemplate($batch);

    expect($code->groups()->pluck('customer_groups.id')->all())->toBe([$keep->id]);
});

it('deletes the built price list of a deleted group (CG-25)', function (): void {
    Storage::fake('local');
    $gone = CustomerGroup::factory()->create();
    $keep = CustomerGroup::factory()->create();
    Storage::disk('local')->put('price-lists/'.$gone->id.'.xlsx', 'x');
    Storage::disk('local')->put('price-lists/'.$keep->id.'.xlsx', 'x');

    app(CustomerGroupService::class)->delete($gone);

    Storage::disk('local')->assertMissing('price-lists/'.$gone->id.'.xlsx');
    Storage::disk('local')->assertExists('price-lists/'.$keep->id.'.xlsx');
});
