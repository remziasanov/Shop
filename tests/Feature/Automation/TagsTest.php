<?php

declare(strict_types=1);

use App\Enums\ExportType;
use App\Enums\OrderStatus;
use App\Enums\TagKind;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Filament\Resources\Tags\TagResource;
use App\Livewire\Staff\OrderCard;
use App\Mail\OrderPlacedCustomerMail;
use App\Mail\OrderStatusChangedCustomerMail;
use App\Models\Customer;
use App\Models\CustomerSegment;
use App\Models\Order;
use App\Models\Tag;
use App\Models\User;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Export\ExportManager;
use App\Services\Export\OrdersExporter;
use App\Services\Export\SegmentCustomersExporter;
use App\Services\Integrations\OrderPayload;
use App\Services\Tags\Tags;
use App\Settings\IntegrationSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

require_once __DIR__.'/../../Support/telegram_staff.php';

beforeEach(function (): void {
    automationOn(['automation_enabled' => false]);
});

it('keeps a dictionary of at most 50 unique names per kind (AR-02)', function (): void {
    $tags = app(Tags::class);
    $admin = User::factory()->admin()->create();
    $tags->create($admin, ['kind' => 'order', 'name' => 'Крупный', 'tone' => 'warning']);
    $tags->create($admin, ['kind' => 'customer', 'name' => 'Крупный', 'tone' => 'info']);

    expect(fn () => $tags->create($admin, ['kind' => 'order', 'name' => 'крупный', 'tone' => 'info']))->toThrow(ValidationException::class)
        ->and(fn () => $tags->create($admin, ['kind' => 'order', 'name' => str_repeat('а', 41), 'tone' => 'info']))->toThrow(ValidationException::class)
        ->and(fn () => $tags->create($admin, ['kind' => 'order', 'name' => 'x', 'tone' => '#ff0000']))->toThrow(ValidationException::class)
        ->and(fn () => $tags->create(staffWith(['orders.update']), ['kind' => 'order', 'name' => 'y', 'tone' => 'info']))->toThrow(AuthorizationException::class);

    Tag::factory()->count(49)->create(['kind' => TagKind::Order]);
    expect(fn () => $tags->create($admin, ['kind' => 'order', 'name' => 'Ещё', 'tone' => 'info']))->toThrow(ValidationException::class);
});

it('manages the dictionary in the admin (AR-02)', function (): void {
    $this->actingAs(staffWith(['tags.manage']));
    expect(TagResource::canViewAny())->toBeTrue();

    Livewire::test(ManageTags::class)->callAction('create', ['kind' => 'order', 'name' => 'Подарок', 'tone' => 'success', 'position' => 1])->assertHasNoActionErrors();
    $tag = Tag::query()->sole();
    Livewire::test(ManageTags::class)->callTableAction('edit', $tag, ['name' => 'Подарочный', 'tone' => 'danger']);
    expect($tag->refresh()->name)->toBe('Подарочный');
    Livewire::test(ManageTags::class)->callTableAction('delete', $tag);
    expect(Tag::query()->count())->toBe(0);
});

it('puts tags on orders with the bulk action, filters the list and moves updated_at (AR-02, API-06)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $tag = orderTag();
    [$first, $second, $third] = Order::factory()->order()->count(3)->create(['updated_at' => now()->subDay()])->all();

    Livewire::test(ListOrders::class)
        ->callTableBulkAction('tags', [$first, $second], ['operation' => 'put', 'tag_ids' => [$tag->id]])
        ->assertTableColumnExists('tag_list')
        ->filterTable('tags', [$tag->id])
        ->assertCanSeeTableRecords([$first, $second])
        ->assertCanNotSeeTableRecords([$third]);

    expect($first->tags()->pluck('name')->all())->toBe(['Крупный'])
        ->and($first->refresh()->updated_at->isToday())->toBeTrue()
        ->and($third->refresh()->updated_at->isToday())->toBeFalse();

    Livewire::test(ListOrders::class)->callTableBulkAction('tags', [$first], ['operation' => 'remove', 'tag_ids' => [$tag->id]]);
    expect($first->tags()->count())->toBe(0)->and($second->tags()->count())->toBe(1);

    Livewire::test(ViewOrder::class, ['record' => $third->uuid])->callAction('tags', ['tag_ids' => [$tag->id]])->assertSee('Крупный');
    expect($third->tags()->count())->toBe(1);
});

it('puts tags on customers and filters them, by customers.update (AR-02)', function (): void {
    $this->actingAs(User::factory()->admin()->create());
    $tag = customerTag('VIP');
    [$first, $second] = Customer::factory()->count(2)->create()->all();

    Livewire::test(ListCustomers::class)
        ->callTableBulkAction('tags', [$first], ['operation' => 'put', 'tag_ids' => [$tag->id]])
        ->filterTable('tags', [$tag->id])
        ->assertCanSeeTableRecords([$first])
        ->assertCanNotSeeTableRecords([$second]);
    Livewire::test(ViewCustomer::class, ['record' => $second->getRouteKey()])->callAction('tags', ['tag_ids' => [$tag->id]])->assertSee('VIP');

    expect($second->tags()->count())->toBe(1)
        ->and(fn () => app(Tags::class)->apply(staffWith(['customers.view']), TagKind::Customer, [$first->id], [$tag->id], false))->toThrow(AuthorizationException::class);
});

it('adds «Метки» to the exports while tags are on, safe against formulas (AR-02, NF-177)', function (): void {
    Storage::fake('local');
    $admin = User::factory()->admin()->create();
    $order = newOrder();
    $customer = Customer::factory()->create(['email_verified_at' => now()]);
    app(Tags::class)->apply($admin, TagKind::Order, [$order->id], [orderTag('=1+1')->id], true);
    app(Tags::class)->apply($admin, TagKind::Customer, [$customer->id], [customerTag('VIP')->id], true);

    $export = app(ExportManager::class)->request(ExportType::Orders, [], $admin);
    $rows = xlsxRows(Storage::disk('local')->path($export->file_path));

    expect(end($rows[0]))->toBe('Метки')->and(end($rows[1]))->toBe("'=1+1")
        ->and(app(OrdersExporter::class)->count(['tag_ids' => [Tag::query()->where('name', '=1+1')->value('id')]]))->toBe(1);

    $segment = CustomerSegment::factory()->create();
    DB::table('customer_segments')->where('id', $segment->id)->update(['build_no' => 1, 'members_count' => 1, 'built_at' => now()]);
    DB::table('customer_segment_members')->insert(['segment_id' => $segment->id, 'customer_id' => $customer->id, 'build_no' => 1]);
    $path = Storage::disk('local')->path('segment.xlsx');
    app(SegmentCustomersExporter::class)->export(['segment_id' => $segment->id], $path);
    expect(end(xlsxRows($path)[0]))->toBe('Метки');

    app(IntegrationSettings::class)->tags_enabled = false;
    app(IntegrationSettings::class)->save();
    $export = app(ExportManager::class)->request(ExportType::Orders, [], $admin);
    expect(xlsxRows(Storage::disk('local')->path($export->file_path))[0])->not->toContain('Метки')
        // The tags are kept (AR-01).
        ->and(DB::table('order_tag')->count())->toBe(1);
});

it('shows tags to no customer: not in the cabinet and not in the letters (AR-02)', function (): void {
    $customer = Customer::factory()->create(['email_verified_at' => now()]);
    $order = newOrder(['customer_id' => $customer->id]);
    app(Tags::class)->apply(User::factory()->admin()->create(), TagKind::Order, [$order->id], [orderTag('Секретная метка')->id], true);
    app(Tags::class)->apply(User::factory()->admin()->create(), TagKind::Customer, [$customer->id], [customerTag('Секретный покупатель')->id], true);

    signInCustomer($this, $customer);

    foreach ([route('customer.profile'), route('customer.orders'), route('customer.orders.show', $order->uuid)] as $url) {
        $this->get($url)->assertOk()->assertDontSee('Секретн');
    }

    expect((new OrderPlacedCustomerMail($order))->render())->not->toContain('Секретн')
        ->and((new OrderStatusChangedCustomerMail($order, OrderStatus::Confirmed))->render())->not->toContain('Секретн');
});

it('puts the tags of the customer only into the customer block of the representation (AR-02, D-412)', function (): void {
    $customer = Customer::factory()->create();
    $order = newOrder(['customer_id' => $customer->id]);
    app(Tags::class)->apply(User::factory()->admin()->create(), TagKind::Customer, [$customer->id], [customerTag('VIP')->id], true);
    $settings = app(IntegrationSettings::class);
    $settings->integrations_policy_ack = true;
    $settings->save();

    $without = app(OrderPayload::class)->build($order->fresh());
    $with = app(OrderPayload::class)->build($order->fresh(), true);

    expect(json_encode($without, JSON_UNESCAPED_UNICODE))->not->toContain('VIP')
        ->and($with['customer']['tags'])->toBe(['VIP']);
});

it('removes the tags of an anonymized customer (AR-02, CA-17)', function (): void {
    $customer = Customer::factory()->create();
    app(Tags::class)->apply(User::factory()->admin()->create(), TagKind::Customer, [$customer->id], [customerTag()->id], true);

    app(CustomerAnonymizer::class)->anonymize($customer);

    expect(DB::table('customer_tag')->count())->toBe(0);
});

it('shows the tags on the card of the «Рабочее место» while on, with no way to change them (AR-12)', function (): void {
    staffBot();
    [$user] = linkedStaff();
    $order = newOrder();
    app(Tags::class)->apply(User::factory()->admin()->create(), TagKind::Order, [$order->id], [orderTag()->id], true);
    session()->put(staffSession($user));
    $this->actingAs($user, 'telegram_staff');

    Livewire::test(OrderCard::class, ['orderId' => $order->id])->assertSee('Крупный')->assertSeeHtml('data-staff-tags');

    app(IntegrationSettings::class)->tags_enabled = false;
    app(IntegrationSettings::class)->save();
    Livewire::test(OrderCard::class, ['orderId' => $order->id])->assertDontSeeHtml('data-staff-tags');
});
