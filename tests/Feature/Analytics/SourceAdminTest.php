<?php

declare(strict_types=1);

use App\Enums\OrderType;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\Analytics\SourceOptions;
use App\Services\Analytics\TrafficSource;
use App\Services\Content\DefaultPageTemplates;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Export\OrdersExporter;
use App\Services\Orders\OrderQuery;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

/**
 * The source of a request in the admin panel, the export and the deletion of a customer (AN-17, AN-18, NF-78).
 */
beforeEach(function (): void {
    Cache::flush();
    $this->actingAs(User::factory()->admin()->create());
});

it('computes the source shown: labels, promo link, referrer, channel (AN-17)', function (): void {
    $link = promoLink(['name' => 'Листовка']);
    $labels = Order::factory()->withSource('yandex', 'cpc')->create();
    $byLink = Order::factory()->create();
    $byLink->forceFill(['promo_link_id' => $link->id])->save();
    $byHost = Order::factory()->create();
    $byHost->forceFill(['referrer_host' => 'vk.com'])->save();
    $none = Order::factory()->create();

    expect(array_map(fn (Order $order): string => TrafficSource::describe($order->refresh()), [$labels, $byLink, $byHost, $none]))
        ->toBe(['yandex / cpc', 'Листовка', 'vk.com', 'Сайт']);
});

it('has a hidden «Источник» column and filters by source and campaign (AN-18)', function (): void {
    $a = Order::factory()->withSource('yandex', 'cpc')->create();
    $a->forceFill(['utm_campaign' => 'spring'])->save();
    $b = Order::factory()->withSource('google', 'organic')->create();
    $c = Order::factory()->create();

    Livewire::test(ListOrders::class)
        ->assertTableColumnExists('source')
        ->assertCanNotRenderTableColumn('source')
        ->filterTable('source', 'yandex')->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b, $c])
        ->resetTableFilters()
        ->filterTable('campaign', ['campaign' => 'spring'])->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b, $c]);

    expect(OrderQuery::apply(Order::query(), ['source' => 'google'])->pluck('id')->all())->toBe([$b->id])
        ->and(OrderQuery::apply(Order::query(), ['campaign' => 'spr'])->count())->toBe(0);
});

it('offers the most frequent sources of 90 days, cached (AN-18)', function (): void {
    Order::factory()->count(2)->withSource('yandex')->create();
    Order::factory()->withSource('google')->create();
    Order::factory()->withSource('old')->create(['created_at' => now()->subDays(120)]);

    expect(array_keys(app(SourceOptions::class)->all()))->toBe(['yandex', 'google']);

    Order::factory()->withSource('later')->create();
    expect(app(SourceOptions::class)->all())->not->toHaveKey('later');
});

it('shows the source block in the card of a request (AN-18)', function (): void {
    $order = Order::factory()->withSource('yandex', 'cpc')->withItems()->create();
    $order->forceFill(['utm_campaign' => 'Весна', 'referrer_host' => 'ya.ru', 'utm_term' => '<b>стол</b>'])->save();
    $plain = Order::factory()->withItems()->create();

    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->assertSee('Страница входа')->assertSee('Весна')->assertSee('ya.ru')->assertDontSee('<b>стол</b>', false);
    Livewire::test(ViewOrder::class, ['record' => $plain->getRouteKey()])->assertDontSee('Страница входа');
});

it('exports the source, the traffic channel and the campaign, following the filters (AN-18)', function (): void {
    $order = Order::factory()->withSource('yandex', 'cpc')->create();
    $order->forceFill(['utm_campaign' => 'spring'])->save();
    Order::factory()->withSource('google')->create();

    $params = Livewire::test(ListOrders::class)->filterTable('source', 'yandex')->filterTable('campaign', ['campaign' => 'spring'])->instance()->exportParams();
    expect($params)->toMatchArray(['source' => 'yandex', 'campaign' => 'spring']);

    $path = tempnam(sys_get_temp_dir(), 'src').'.xlsx';
    app(OrdersExporter::class)->export($params, $path);
    $rows = SimpleExcelReader::create($path)->noHeaderRow()->getRows()->values()->all();
    unlink($path);

    expect($rows)->toHaveCount(2)
        ->and(array_slice($rows[0], -3))->toBe(['Источник', 'Канал трафика', 'Кампания'])
        ->and(array_slice($rows[1], -3))->toBe(['yandex', 'cpc', 'spring']);
});

it('erases the referrer and the landing page of a deleted customer and keeps the labels (NF-78)', function (): void {
    $customer = Customer::factory()->create();
    $order = Order::factory()->withSource('yandex', 'cpc')->create(['customer_id' => $customer->id, 'type' => OrderType::Order]);
    $order->forceFill(['referrer_host' => 'ya.ru', 'utm_campaign' => 'spring'])->save();

    app(CustomerAnonymizer::class)->anonymize($customer);

    $order->refresh();
    expect([$order->utm_source, $order->utm_medium, $order->utm_campaign, $order->referrer_host, $order->landing_path])
        ->toBe(['yandex', 'cpc', 'spring', null, null]);
});

it('names Metrika and the source cookie in the policy of a new shop (NF-78)', function (): void {
    $policy = collect(DefaultPageTemplates::all())->firstWhere('slug', DefaultPageTemplates::PRIVACY_SLUG)['content'];

    expect($policy)->toContain('Яндекс Метрика')->toContain('shop_src')->toContain('_ym_')->toContain('90 дней');
});
