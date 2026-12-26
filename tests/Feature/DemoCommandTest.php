<?php

declare(strict_types=1);

use App\Enums\AgeRestriction;
use App\Enums\AttributeType;
use App\Enums\CategoryAccessMode;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\ReviewStatus;
use App\Jobs\SendMailNotification;
use App\Jobs\SendOrderNotifications;
use App\Jobs\SendReviewNotification;
use App\Jobs\SendReviewRequest;
use App\Jobs\SendTelegramMessage;
use App\Models\Attribute;
use App\Models\BlogPost;
use App\Models\BlogRubric;
use App\Models\Category;
use App\Models\CategoryFilter;
use App\Models\Collection;
use App\Models\CustomerGroup;
use App\Models\DiscountRule;
use App\Models\FeedBuild;
use App\Models\IndexNowUrl;
use App\Models\OptionType;
use App\Models\OptionValue;
use App\Models\Order;
use App\Models\OrderDiscount;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\OrderStatusHistory;
use App\Models\Page;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Models\ProductImage;
use App\Models\ProductPriceTier;
use App\Models\ProductRelation;
use App\Models\ProductVariant;
use App\Models\PromoCode;
use App\Models\PromoLink;
use App\Models\ReportDay;
use App\Models\Review;
use App\Models\ReviewEvent;
use App\Models\ReviewPhoto;
use App\Models\SearchSynonym;
use App\Models\StockSubscription;
use App\Models\User;
use App\Services\Catalog\AttributeMigrationState;
use App\Services\Demo\DemoDiscountSeeder;
use App\Services\Demo\DemoFeatureSeeder;
use App\Services\Demo\DemoOrderSeeder;
use App\Services\Demo\DemoReviewSeeder;
use App\Services\Demo\DemoWholesaleSeeder;
use App\Services\Pricing\PriceTierService;
use App\Services\Promo\PromoLinkQr;
use App\Settings\ContentSettings;
use App\Settings\DiscountSettings;
use App\Settings\MarketingSettings;
use App\Settings\OrderDeskSettings;
use App\Settings\ReviewSettings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

it('creates a 3-level category tree and about 50 products without images', function (): void {
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    expect(Product::query()->count())->toBeGreaterThanOrEqual(45)
        ->and(Category::query()->count())->toBeBetween(12, 20)
        ->and(Category::query()->max('depth'))->toBe(3)
        ->and(Category::query()->where('slug', 'demo-mebel')->first()?->sales_mode?->value)->toBe('reservation')
        ->and(ProductImage::query()->count())->toBe(0)
        ->and(Product::query()->whereNull('stock_qty')->exists())->toBeTrue()
        ->and(Product::query()->where('stock_qty', 0)->exists())->toBeTrue()
        ->and(Product::query()->where('price_on_request', true)->exists())->toBeTrue();
});

it('gives a few demo products an own age restriction (AG-01)', function (): void {
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    expect(Product::query()->where('sku', 'DEMO-0019')->first()?->age_restriction?->value)->toBe('16')
        ->and(Product::query()->where('sku', 'DEMO-0036')->first()?->age_restriction?->value)->toBe('18')
        ->and(Product::query()->whereNotNull('age_restriction')->count())->toBe(2);
});

it('is idempotent', function (): void {
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();
    $products = Product::query()->count();
    $categories = Category::query()->count();

    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    expect(Product::query()->count())->toBe($products)
        ->and(Category::query()->count())->toBe($categories);
});

it('adds the data of version 2.0: wholesale tiers, variants, filters, a promo code and a promo link, idempotently', function (): void {
    $this->withoutVite();
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    $snapshot = fn (): array => [
        'tiers' => ProductPriceTier::query()->count(),
        'history' => PriceHistory::query()->count(),
        'variants' => ProductVariant::query()->count(),
        'filters' => CategoryFilter::query()->count(),
        'attributes' => Attribute::query()->count(),
        'options' => OptionValue::query()->count(),
        'codes' => PromoCode::query()->count(),
        'links' => PromoLink::query()->count(),
        'products' => Product::query()->count(),
    ];
    $first = $snapshot();
    $opt = CustomerGroup::query()->where('code', 'opt')->firstOrFail();
    $mug = Product::query()->where('name', 'Кружка керамическая Утро')->firstOrFail();

    expect(app(PriceTierService::class)->rows($mug, $opt))->toBe([
        ['min_qty' => 1, 'price' => '351.00'],
        ['min_qty' => 10, 'price' => '312.00'],
        ['min_qty' => 50, 'price' => '273.00'],
    ]);

    $card = Product::query()->where('sku', DemoWholesaleSeeder::SHIRT_SKU)->firstOrFail();
    expect($card->has_variants)->toBeTrue()
        ->and(ProductVariant::query()->where('product_id', $card->id)->count())->toBe(12)
        ->and(OptionType::query()->whereIn('name', ['Цвет', 'Размер'])->count())->toBe(2)
        ->and(PromoCode::query()->where('code', 'DEMO10')->exists())->toBeTrue()
        ->and(PromoLink::query()->where('slug', 'demo-futbolka')->firstOrFail()->promo_code_id)->toBe(PromoCode::query()->where('code', 'DEMO10')->value('id'))
        ->and(Attribute::query()->where('name', 'Мощность')->exists())->toBeTrue()
        ->and(CategoryFilter::query()->count())->toBeGreaterThan(5)
        ->and(app(AttributeMigrationState::class)->isMigrated())->toBeTrue()
        // Characteristics go through the tables on a migrated shop, not only into the JSON.
        ->and(ProductAttributeValue::query()->where('product_id', $mug->id)->count())->toBeGreaterThanOrEqual(4);

    // The wholesale category is hidden from the guest, not from the wholesaler.
    $this->get('/catalog/demo-opt-nabory')->assertNotFound();
    $this->get('/product/'.$card->slug)->assertOk();

    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    expect($snapshot())->toBe($first);
});

it('refuses to run in production without --force', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('shop:demo', ['--no-images' => true])->assertFailed();
    expect(Product::query()->count())->toBe(0);

    $this->artisan('shop:demo', ['--no-images' => true, '--force' => true])->assertSuccessful();
    expect(Product::query()->count())->toBeGreaterThanOrEqual(45);
});

it('removes only demo data with --fresh', function (): void {
    $category = Category::factory()->create();
    $own = Product::factory()->inCategory($category)->create(['sku' => 'OWN-0001']);

    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();
    $this->artisan('shop:demo', ['--no-images' => true, '--fresh' => true])->assertSuccessful();

    expect(Product::query()->where('sku', 'like', 'DEMO-%')->count())->toBeGreaterThanOrEqual(45)
        ->and(Product::query()->whereKey($own->id)->exists())->toBeTrue()
        ->and(Category::query()->whereKey($category->id)->exists())->toBeTrue();

    $this->artisan('shop:demo', ['--no-images' => true, '--fresh' => true])->assertSuccessful();
    expect(Product::query()->whereKey($own->id)->exists())->toBeTrue();
});

it('generates image files for products and does not duplicate them', function (): void {
    Storage::fake('public');

    $this->artisan('shop:demo', ['--limit' => 3])->assertSuccessful();

    $images = ProductImage::query()->get();
    expect(Product::query()->count())->toBe(3)
        ->and($images)->not->toBeEmpty();

    foreach ($images as $image) {
        Storage::disk('public')->assertExists($image->path_large);
    }

    $count = $images->count();
    $this->artisan('shop:demo', ['--limit' => 3])->assertSuccessful();
    expect(ProductImage::query()->count())->toBe($count);
});

it('writes demo characteristics through the JSON migration on a shop that is not migrated yet, with the same filter flags', function (): void {
    attrNotMigrated();

    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    $mug = Product::query()->where('name', 'Кружка керамическая Утро')->firstOrFail();
    $filterable = fn (): array => Attribute::query()->whereIn('name', ['Цвет', 'Материал', 'Размер', 'Гарантия'])->orderBy('name')->pluck('is_filterable', 'name')->all();
    $viaMigrator = $filterable();

    expect(app(AttributeMigrationState::class)->isMigrated())->toBeTrue()
        ->and(ProductAttributeValue::query()->where('product_id', $mug->id)->count())->toBeGreaterThanOrEqual(4)
        ->and($viaMigrator)->toBe(['Гарантия' => true, 'Материал' => true, 'Размер' => true, 'Цвет' => true]);
});

it('gives the characteristics the same flags on a migrated shop', function (): void {
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    expect(Attribute::query()->whereIn('name', ['Цвет', 'Материал', 'Размер', 'Гарантия'])->orderBy('name')->pluck('is_filterable', 'name')->all())
        ->toBe(['Гарантия' => true, 'Материал' => true, 'Размер' => true, 'Цвет' => true]);
});

it('leaves an existing characteristic of another type alone instead of failing', function (): void {
    $size = attrService()->createAttribute(['name' => 'Размер', 'type' => AttributeType::Number, 'unit' => 'см']);

    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    $mug = Product::query()->where('name', 'Кружка керамическая Утро')->firstOrFail();

    expect(Attribute::query()->where('name', 'Размер')->count())->toBe(1)
        ->and(ProductAttributeValue::query()->where('attribute_id', $size->id)->count())->toBe(0)
        ->and(ProductAttributeValue::query()->where('product_id', $mug->id)->count())->toBeGreaterThanOrEqual(3);
});

it('adds the data of version 3.1: links, a synonym group and requests for an out-of-stock product, idempotently (NF-72)', function (): void {
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    $snapshot = fn (): array => [ProductRelation::query()->count(), SearchSynonym::query()->count(), StockSubscription::query()->count()];
    $first = $snapshot();
    $case = Product::query()->where('sku', 'DEMO-0010')->firstOrFail();

    expect($first)->toBe([6, 1, 2])
        ->and($case->stock_qty)->toBe(0)
        ->and(StockSubscription::query()->pluck('product_id')->unique()->all())->toBe([$case->id])
        ->and(SearchSynonym::query()->firstOrFail()->words)->toBe(['толстовка', 'худи', 'свитшот']);

    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();
    expect($snapshot())->toBe($first);

    $this->artisan('shop:demo', ['--no-images' => true, '--fresh' => true])->assertSuccessful();
    expect($snapshot())->toBe($first);
});

it('seeds the «back in stock» requests of a live shop already closed, so that nothing is ever sent (NF-72)', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('shop:demo', ['--no-images' => true, '--force' => true])->assertSuccessful();
    $this->artisan('shop:demo', ['--no-images' => true, '--force' => true])->assertSuccessful();

    expect(StockSubscription::query()->count())->toBe(2)
        ->and(StockSubscription::query()->waiting()->count())->toBe(0);
});

it('shows stage 25 on the demo catalog and switches nothing external on (NF-79)', function (): void {
    Http::preventStrayRequests();
    config(['app.url' => 'https://shop.test']);

    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    $shirt = Product::query()->where('sku', DemoWholesaleSeeder::SHIRT_SKU)->firstOrFail();
    $guest = guestGroup();
    $hidden = Category::query()->where('slug', DemoWholesaleSeeder::WHOLESALE_CATEGORY)->value('id');
    $link = PromoLink::query()->where('slug', DemoWholesaleSeeder::PROMO_LINK)->firstOrFail();
    $settings = app(MarketingSettings::class);

    expect($guest->category_access_mode)->toBe(CategoryAccessMode::AllExcept)
        ->and($guest->categories()->pluck('categories.id')->all())->toContain($hidden)
        ->and(Product::query()->where('age_restriction', AgeRestriction::Age18->value)->exists())->toBeTrue()
        ->and(ProductVariant::query()->where('product_id', $shirt->id)->where('stock_qty', 0)->exists())->toBeTrue()
        ->and(ProductVariant::query()->where('product_id', $shirt->id)->where('stock_qty', '>', 0)->exists())->toBeTrue()
        ->and(Product::query()->where('sku', DemoFeatureSeeder::NO_PHOTO_SKU)->count())->toBe(1)
        ->and(app(PromoLinkQr::class)->url($link))->toBe('https://shop.test/go/demo-futbolka')
        ->and(app(PromoLinkQr::class)->warning($link))->toBeNull()
        ->and([$settings->feed_enabled, $settings->indexnow_enabled, $settings->metrika_enabled, $settings->metrika_counter_id])
        ->toBe([false, false, false, null])
        // Nothing is queued for IndexNow and no feed build is started.
        ->and(IndexNowUrl::query()->count())->toBe(0)
        ->and(FeedBuild::query()->count())->toBe(0)
        ->and(Product::query()->where('sku', DemoFeatureSeeder::NO_PHOTO_SKU)->firstOrFail()->images()->count())->toBe(0);
});

it('adds demo requests of version 3.1 with payments and a tracking number, sends nothing and leaves the switches off (NF-88)', function (): void {
    Mail::fake();
    Queue::fake();
    $first = User::factory()->admin()->create();
    $second = User::factory()->manager()->create();

    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    $demo = fn () => Order::query()->where('customer_email', 'like', 'demo-order-%@example.com');
    $settings = app(OrderDeskSettings::class)->refresh();

    expect($demo()->count())->toBe(17)
        ->and($demo()->whereNotNull('manager_id')->distinct()->orderBy('manager_id')->pluck('manager_id')->all())->toBe([$first->id, $second->id])
        ->and($demo()->where('status', OrderStatus::Expired->value)->count())->toBe(1)
        ->and(ReportDay::query()->count())->toBe(0)
        ->and($demo()->where('channel', OrderChannel::Manual->value)->count())->toBe(2)
        ->and($demo()->where('customer_group_name', 'Опт')->count())->toBe(1)
        ->and($demo()->pluck('channel')->map->value->unique()->sort()->values()->all())->toBe(['manual', 'pwa', 'telegram', 'web'])
        ->and($demo()->pluck('payment_status')->map->value->unique()->sort()->values()->all())->toBe(['paid', 'partial', 'refunded', 'unpaid'])
        ->and($demo()->whereNotNull('tracking_number')->exists())->toBeTrue()
        ->and($demo()->whereNotNull('promo_code')->exists())->toBeTrue()
        ->and($demo()->min('created_at'))->toBeLessThan(now()->subDays(80)->toDateTimeString())
        ->and(OrderItem::query()->whereIn('order_id', $demo()->select('id'))->whereNull('cost_price')->count())->toBe(0)
        ->and([$settings->payments_enabled, $settings->tracking_enabled, $settings->manual_order_enabled, $settings->manager_field_enabled, $settings->saved_views_enabled, $settings->reports_enabled])
        ->toBe([false, false, false, false, false, false]);

    Mail::assertNothingOutgoing();
    Queue::assertNotPushed(SendOrderNotifications::class);
    Queue::assertNotPushed(SendMailNotification::class);
    Queue::assertNotPushed(SendTelegramMessage::class);

    $snapshot = fn (): array => [Order::withTrashed()->count(), OrderItem::query()->count(), OrderPayment::query()->count(), OrderStatusHistory::query()->count()];
    $first = $snapshot();
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();
    expect($snapshot())->toBe($first);

    $this->artisan('shop:demo', ['--no-images' => true, '--fresh' => true])->assertSuccessful();
    expect($demo()->count())->toBe(17)->and(Order::withTrashed()->count())->toBe(19);
});

it('marks the report days of the demo requests, and again when they are removed, while the reports are on (NF-88, RP-07)', function (): void {
    Mail::fake();
    Queue::fake();
    User::factory()->admin()->create();
    $settings = app(OrderDeskSettings::class);
    $settings->reports_enabled = true;
    $settings->save();
    $dirty = fn (): array => ReportDay::query()->whereNotNull('dirty_at')->orderBy('day')->get()
        ->map(fn (ReportDay $row): string => substr((string) $row->getRawOriginal('day'), 0, 10))->all();

    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    $days = Order::query()->get()->map(fn (Order $order): string => $order->created_at->format('Y-m-d'))->unique()->sort()->values()->all();
    expect($days)->not->toBeEmpty()->and($dirty())->toBe($days)
        ->and($days[0])->toBeLessThan(now()->subDays(80)->format('Y-m-d'));

    ReportDay::query()->update(['dirty_at' => null]);
    app(DemoOrderSeeder::class)->fresh();

    // The two requests of the loyalty demo (NF-157) stay: their own seeder removes them.
    expect(Order::withTrashed()->count())->toBe(2)->and($dirty())->toBe($days);
});

it('warns that the expired demo reservation was left out next to a long-overdue hold, and still adds the inquiry (NF-88)', function (): void {
    Mail::fake();
    Queue::fake();
    User::factory()->admin()->create();
    $own = Order::factory()->reservation()->status(OrderStatus::Reserved)->reservedUntil(now()->subDays(60))->create();

    $this->artisan('shop:demo', ['--no-images' => true])
        ->expectsOutputToContain('Истёкший демо-резерв пропущен')
        ->assertSuccessful();

    expect($own->refresh()->status)->toBe(OrderStatus::Reserved)
        ->and(Order::query()->where('customer_email', 'demo-order-33@example.com')->exists())->toBeFalse()
        ->and(Order::query()->where('customer_email', 'demo-order-32@example.com')->exists())->toBeTrue();
});

it('keeps the demo inquiry and the expired reservation when the demo reservation fails (NF-88)', function (): void {
    Mail::fake();
    Queue::fake();
    User::factory()->admin()->create();
    Order::creating(function (Order $order): void {
        if ($order->customer_email === 'demo-order-31@example.com') {
            throw new RuntimeException('reservation refused');
        }
    });

    $this->artisan('shop:demo', ['--no-images' => true])
        ->expectsOutputToContain('demo reservation: reservation refused')
        ->assertSuccessful();

    expect(Order::query()->where('customer_email', 'demo-order-31@example.com')->exists())->toBeFalse()
        ->and(Order::query()->where('customer_email', 'demo-order-32@example.com')->exists())->toBeTrue()
        ->and(Order::query()->where('customer_email', 'demo-order-33@example.com')->exists())->toBeTrue();
});

it('adds demo reviews and switched-off discount rules of version 3.2, idempotently, with every switch off (NF-96)', function (): void {
    Mail::fake();
    Queue::fake();
    User::factory()->admin()->create();

    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    $snapshot = fn (): array => [
        Review::query()->count(), ReviewEvent::query()->count(), DiscountRule::query()->count(),
        (int) Product::query()->sum('reviews_count'), (int) Product::query()->sum('rating_sum'),
    ];
    $first = $snapshot();

    expect(Review::query()->count())->toBe(DemoReviewSeeder::COUNT)
        ->and(Review::query()->distinct()->count('product_id'))->toBe(count(DemoReviewSeeder::PRODUCTS))
        ->and(Review::query()->pluck('status')->map->value->unique()->sort()->values()->all())->toBe(['hidden', 'pending', 'published', 'rejected'])
        ->and(Review::query()->whereNotNull('reply')->count())->toBeGreaterThan(2)
        ->and(Review::query()->whereNotNull('flags')->count())->toBeGreaterThan(2)
        ->and(Review::query()->where('verified_purchase', true)->count())->toBeGreaterThanOrEqual(4)
        ->and(ReviewPhoto::query()->count())->toBe(0)
        // The rating columns hold the published reviews only (RV-15).
        ->and($first[3])->toBe(Review::query()->where('status', ReviewStatus::Published->value)->count())
        ->and($first[4])->toBe((int) Review::query()->where('status', ReviewStatus::Published->value)->sum('rating'))
        ->and(DiscountRule::query()->count())->toBe(5)
        ->and(DiscountRule::query()->where('is_active', true)->count())->toBe(0)
        ->and(app(ReviewSettings::class)->enabled)->toBeFalse()
        ->and(app(ReviewSettings::class)->requests_enabled)->toBeFalse()
        ->and(app(DiscountSettings::class)->enabled)->toBeFalse();

    // The made-up buyers of the completed demo requests are never reminded (RV-28).
    $completed = Order::query()->where('customer_email', 'like', 'demo-order-%@example.com')->where('status', OrderStatus::Completed->value);
    expect((clone $completed)->count())->toBeGreaterThan(0)
        ->and((clone $completed)->whereNull('review_request_sent_at')->count())->toBe(0);

    Mail::assertNothingOutgoing();
    Queue::assertNotPushed(SendReviewNotification::class);
    Queue::assertNotPushed(SendReviewRequest::class);

    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();
    expect($snapshot())->toBe($first);

    $this->artisan('shop:demo', ['--no-images' => true, '--fresh' => true])->assertSuccessful();
    expect($snapshot())->toBe($first);
});

it('archives a demo rule that is in an order on --fresh and creates a new switched-off one in its place (NF-96, DS-18)', function (): void {
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    $used = DiscountRule::query()->where('name', 'like', DemoDiscountSeeder::NAME_PREFIX.'%')->orderBy('id')->firstOrFail();
    $name = $used->name;
    OrderDiscount::factory()->create(['discount_rule_id' => $used->id]);

    $usable = fn () => DiscountRule::query()->whereNull('archived_at');

    foreach (range(1, 2) as $run) {
        $this->artisan('shop:demo', ['--no-images' => true, '--fresh' => true])->assertSuccessful();

        expect($used->refresh()->archived_at)->not->toBeNull()
            ->and($used->name)->toBe($name.DemoDiscountSeeder::ARCHIVED_SUFFIX)
            ->and($usable()->count())->toBe(5)
            ->and($usable()->where('name', $name)->count())->toBe(1)
            ->and(DiscountRule::query()->count())->toBe(6)
            ->and(DiscountRule::query()->where('is_active', true)->count())->toBe(0);
    }
});

it('adds the demo content of stage 28 idempotently, with both switches off and nothing queued (NF-105)', function (): void {
    Queue::fake();
    Mail::fake();
    setSettings(MarketingSettings::class, ['indexnow_enabled' => true, 'indexnow_key' => '0123456789abcdef0123456789abcdef']);
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();
    IndexNowUrl::query()->delete();
    $count = fn (): array => [BlogRubric::query()->count(), BlogPost::query()->count(), Collection::query()->count(), Page::query()->where('slug', 'like', 'demo-%')->count()];
    $first = $count();
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();

    expect($first)->toBe([3, 6, 4, 1])
        ->and($count())->toBe($first)
        ->and(BlogPost::query()->visible()->count())->toBe(4)
        ->and(BlogPost::query()->where('status', 'draft')->count())->toBe(1)
        ->and(BlogPost::query()->where('published_at', '>', now())->count())->toBe(1)
        ->and(BlogPost::query()->visible()->whereNotNull('blocks')->count())->toBe(2)
        ->and(Collection::query()->where('is_active', true)->count())->toBe(0)
        ->and(Category::query()->where('slug', 'demo-posuda')->value('blocks_bottom'))->not->toBeNull()
        ->and(app(ContentSettings::class)->blog_enabled)->toBeFalse()
        ->and(app(ContentSettings::class)->collections_enabled)->toBeFalse()
        ->and(IndexNowUrl::query()->count())->toBe(0);
    Mail::assertNothingSent();

    $this->artisan('shop:demo', ['--no-images' => true, '--fresh' => true])->assertSuccessful();
    expect($count())->toBe($first);
});

it('leaves the owner\'s own demo-… records with --fresh (NF-105)', function (): void {
    $this->artisan('shop:demo', ['--no-images' => true])->assertSuccessful();
    Page::factory()->create(['slug' => 'demo-zal']);
    BlogRubric::factory()->create(['slug' => 'demo-moi']);
    BlogPost::factory()->create(['slug' => 'demo-moya-statya']);
    Collection::factory()->create(['slug' => 'demo-moya-podborka']);

    $this->artisan('shop:demo', ['--no-images' => true, '--fresh' => true])->assertSuccessful();

    expect(Page::query()->where('slug', 'demo-zal')->exists())->toBeTrue()
        ->and(BlogRubric::query()->where('slug', 'demo-moi')->exists())->toBeTrue()
        ->and(BlogPost::query()->where('slug', 'demo-moya-statya')->exists())->toBeTrue()
        ->and(Collection::query()->where('slug', 'demo-moya-podborka')->exists())->toBeTrue()
        ->and(BlogPost::query()->count())->toBe(7);
});
