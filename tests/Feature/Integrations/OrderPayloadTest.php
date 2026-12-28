<?php

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemComponent;
use App\Models\OrderTag;
use App\Models\Tag;
use App\Services\Integrations\OrderPayload;
use App\Settings\IntegrationSettings;
use Illuminate\Support\Facades\DB;

function payloadOrder(): Order
{
    $customer = Customer::factory()->create();
    $order = Order::factory()->create([
        'number' => 'Z-00077', 'customer_name' => 'Секрет Секретов', 'customer_phone' => '+79001112233', 'customer_email' => 'secret@buyer.test',
        'delivery_address' => 'г. Тайный, ул. Скрытая, 5', 'customer_comment' => 'Комментарий покупателя', 'manager_comment' => 'Только для менеджера',
        'items_total' => '2469.00', 'total' => '2500.00', 'delivery_price' => '31.00', 'consent_ip' => '198.51.100.7', 'user_agent' => 'SecretAgent/1.0',
    ]);
    $order->forceFill([
        'customer_id' => $customer->id,
        'payer_snapshot' => ['company' => ['name' => 'ООО «Тайна»', 'inn' => '7701234567', 'kpp' => null, 'ogrn' => null, 'legal_address' => 'г. Юр, д. 9']],
        'promo_code' => 'SECRETCODE', 'promo_discount' => '10.00',
    ])->save();
    OrderItem::factory()->create(['order_id' => $order->id, 'sku' => 'A-1', 'name' => 'Товар', 'price' => '1234.50', 'qty' => 2, 'total' => '2469.00', 'cost_price' => '777.77']);

    return $order->fresh();
}

function policyAck(bool $value): void
{
    $settings = app(IntegrationSettings::class);
    $settings->integrations_policy_ack = $value;
    $settings->save();
}

/** Every string value of the payload joined, for substring searches. */
function payloadText(array $payload): string
{
    return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

it('holds no customer contacts, staff comment, costs or codes by default (D-398, WH-04)', function (): void {
    policyAck(true);
    $payload = app(OrderPayload::class)->build(payloadOrder());
    $text = payloadText($payload);

    foreach (['Секрет Секретов', '79001112233', 'secret@buyer.test', 'Скрытая', 'Комментарий покупателя', 'Только для менеджера', 'Тайна', '7701234567', 'SECRETCODE', '198.51.100.7', 'SecretAgent', '777.77'] as $secret) {
        expect($text)->not->toContain($secret);
    }

    expect($payload)->not->toHaveKey('customer')
        ->and($payload['has_company'])->toBeTrue()
        ->and($payload['customer_id'])->toBeInt()
        ->and($payload['number'])->toBe('Z-00077')
        ->and($payload['totals']['total'])->toBe('2500.00')
        ->and($payload['totals']['promo_discount'])->toBe('10.00')
        ->and($payload['items'][0])->toMatchArray(['sku' => 'A-1', 'price' => '1234.50', 'quantity' => 2, 'total' => '2469.00'])
        ->and($payload['created_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/')
        ->and($payload)->not->toHaveKey('tags');
});

it('adds the customer block only with the permission AND the policy flag (NF-178)', function (): void {
    $order = payloadOrder();
    $builder = fn (): OrderPayload => app(OrderPayload::class);

    policyAck(false);
    expect($builder()->build($order, withContacts: true))->not->toHaveKey('customer');

    policyAck(true);
    expect($builder()->build($order))->not->toHaveKey('customer');

    $payload = $builder()->build($order, withContacts: true);
    expect($payload['customer'])->toMatchArray(['name' => 'Секрет Секретов', 'phone' => '+79001112233', 'email' => 'secret@buyer.test', 'comment' => 'Комментарий покупателя'])
        ->and($payload['customer']['company']['name'])->toBe('ООО «Тайна»')
        ->and(payloadText($payload))->not->toContain('Только для менеджера', 'SECRETCODE', '777.77');

    // Removing the flag stops the transfer at once.
    policyAck(false);
    expect($builder()->build($order, withContacts: true))->not->toHaveKey('customer');
});

it('lists the composition of a bundle without purchase prices, truncates long orders and adds tags when on', function (): void {
    $order = Order::factory()->create();
    $bundle = OrderItem::factory()->create(['order_id' => $order->id]);
    $bundle->forceFill(['is_bundle' => true])->save();
    OrderItemComponent::factory()->create(['order_item_id' => $bundle->id, 'sku' => 'PART-1', 'cost_price' => '55.55']);
    OrderItem::factory()->count(2)->create(['order_id' => $order->id]);
    $tag = Tag::factory()->create(['name' => 'Крупный']);
    OrderTag::factory()->create(['order_id' => $order->id, 'tag_id' => $tag->id]);

    $settings = app(IntegrationSettings::class);
    $settings->tags_enabled = true;
    $settings->save();

    $payload = app(OrderPayload::class)->build($order->fresh(), maxItems: 2);

    expect($payload['items'])->toHaveCount(2)
        ->and($payload['items_truncated'])->toBeTrue()
        ->and($payload['items'][0]['components'][0]['sku'])->toBe('PART-1')
        ->and($payload['tags'])->toBe(['Крупный'])
        ->and(payloadText($payload))->not->toContain('55.55');

    expect(app(OrderPayload::class)->build($order->fresh()))->not->toHaveKey('items_truncated');
});

it('reports a deleted request as a tombstone without contents and sums (API-06)', function (): void {
    $order = payloadOrder();
    $order->delete();

    $payload = app(OrderPayload::class)->build(Order::withTrashed()->findOrFail($order->id), withContacts: true);

    expect(array_keys($payload))->toBe(['number', 'uuid', 'deleted', 'deleted_at'])->and($payload['deleted'])->toBeTrue();
});

it('needs no query per order once the relations are loaded (API-06)', function (): void {
    foreach (range(1, 3) as $i) {
        OrderItem::factory()->create(['order_id' => Order::factory()->create()->id]);
    }

    $builder = app(OrderPayload::class);
    app(IntegrationSettings::class)->tags_enabled;
    DB::enableQueryLog();
    $orders = Order::query()->with($builder->relations())->get();
    $orders->each(fn (Order $order) => $builder->build($order));

    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(3);
});
