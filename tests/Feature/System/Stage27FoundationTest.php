<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/order_edit.php';

use App\Enums\AuditAction;
use App\Enums\CustomerTelegramEvent;
use App\Enums\DiscountFloor;
use App\Enums\DiscountRuleType;
use App\Enums\ExportType;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PhoneVerificationPurpose;
use App\Enums\PromoFailure;
use App\Enums\ReviewAuthorMode;
use App\Enums\ReviewPublishMode;
use App\Enums\ReviewStatus;
use App\Enums\VerificationPurpose;
use App\Filament\Pages\Settings\ManageDiscountSettings;
use App\Filament\Pages\Settings\ManageReviewSettings;
use App\Models\AdminAuditEntry;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\DiscountRule;
use App\Models\DiscountRuleTarget;
use App\Models\Order;
use App\Models\OrderDiscount;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use App\Models\ReviewEvent;
use App\Models\ReviewPhoto;
use App\Models\ReviewRequestOptout;
use App\Models\Role;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\System\CheckResult;
use App\Services\System\EnvironmentChecker;
use App\Services\Telegram\CustomerTelegramPreferences;
use App\Services\Users\PermissionRegistry;
use App\Settings\DiscountSettings;
use App\Settings\ReviewSettings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * Stage 27 «Отзывы и автоматические скидки» foundation (TZ section 38): settings, rights, tables, models, the
 * completion time of an order and the «nothing changed after migrate» baseline.
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
});

function stage27Check(string $key): CheckResult
{
    return collect(app(EnvironmentChecker::class)->run())->firstWhere('key', $key);
}

/** @param  array<string, mixed>  $values */
function reviewSettings(array $values): ReviewSettings
{
    $settings = app(ReviewSettings::class);

    foreach ($values as $key => $value) {
        $settings->{$key} = $value;
    }

    $settings->save();

    return $settings;
}

/** The pages as they are once a tab is live: the rights and the save are testable before that. */
class LiveReviewSettings extends ManageReviewSettings
{
    public static function hasLiveTab(): bool
    {
        return true;
    }
}

class LiveDiscountSettings extends ManageDiscountSettings
{
    public static function hasLiveTab(): bool
    {
        return true;
    }
}

// ------------------------------------------------------------------ settings (NF-89)

it('has both features off after an update with the defaults of section 38 (NF-89, RV-01, DS-01, DS-11)', function (): void {
    $reviews = app(ReviewSettings::class);
    $discounts = app(DiscountSettings::class);

    expect([$reviews->enabled, $reviews->photos_enabled, $reviews->requests_enabled, $reviews->guest_phone_enabled, $discounts->enabled])
        ->each->toBeFalse()
        ->and($reviews->author_mode)->toBe(ReviewAuthorMode::Buyers)
        ->and($reviews->publish_mode)->toBe(ReviewPublishMode::Moderated)
        ->and($reviews->photos_need_moderation)->toBeTrue()
        ->and($reviews->edit_window_minutes)->toBe(60)
        ->and($reviews->stop_words)->toBe([])
        ->and($reviews->reject_reasons)->toHaveCount(5)
        ->and($reviews->requests_since)->toBeNull()
        ->and($reviews->request_days)->toBe(7)
        ->and($reviews->request_consent->value)->toBe('opt_in')
        ->and($reviews->author_name_format->value)->toBe('initial')
        ->and($reviews->on_account_deletion->value)->toBe('delete')
        ->and($discounts->floor)->toBe(DiscountFloor::None);
});

it('keeps both settings pages out of the menu and closed while no tab is live (NF-89)', function (string $page, string $title): void {
    $this->actingAs(User::factory()->admin()->create());
    $live = array_filter($page::TABS, fn (string $tab): bool => $tab::isLive()) !== [];
    $response = $this->get($page::getUrl());

    expect($page::canAccess())->toBe($live)
        ->and($page::shouldRegisterNavigation())->toBe($live);
    $live ? $response->assertOk()->assertSee($title) : $response->assertForbidden();
})->with([
    [ManageReviewSettings::class, 'Отзывы'],
    [ManageDiscountSettings::class, 'Автоскидки'],
]);

it('opens a settings page only with its rights (NF-90)', function (string $page, string $key): void {
    $this->actingAs(staffWith(['dashboard.view', 'settings.marketing.update']));
    expect($page::canAccess())->toBeFalse();

    $this->actingAs(staffWith(['dashboard.view', 'settings.'.$key.'.view']));
    expect($page::canAccess())->toBeTrue()
        ->and(Livewire::test($page)->instance()->canEdit())->toBeFalse();

    $this->actingAs(staffWith(['dashboard.view', 'settings.'.$key.'.update']));
    expect(Livewire::test($page)->instance()->canEdit())->toBeTrue();
})->with([
    [LiveReviewSettings::class, 'reviews'],
    [LiveDiscountSettings::class, 'discounts'],
]);

it('saves a page without touching the values of hidden tabs (NF-89)', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(LiveReviewSettings::class)->call('save')->assertHasNoFormErrors();
    Livewire::test(LiveDiscountSettings::class)->call('save')->assertHasNoFormErrors();

    app()->forgetInstance(ReviewSettings::class);
    expect(app(ReviewSettings::class)->enabled)->toBeFalse()
        ->and(app(ReviewSettings::class)->reject_reasons)->toHaveCount(5)
        ->and(app(ReviewSettings::class)->author_mode)->toBe(ReviewAuthorMode::Buyers)
        ->and(app(DiscountSettings::class)->floor)->toBe(DiscountFloor::None);
});

it('converts the form values to the types of the settings and remembers when reminders were switched on (NF-89, RV-26)', function (): void {
    $mutate = fn (array $data): array => Closure::bind(fn (): array => $this->mutateFormDataBeforeSave($data), new ManageReviewSettings, ManageReviewSettings::class)();

    $data = $mutate([
        'author_mode' => 'customers',
        'publish_mode' => 'instant',
        'edit_window_minutes' => '30',
        'stop_words' => " Спам \n\nСпам\r\nмусор",
        'reject_reasons' => "Повтор\n",
        'enabled' => true,
        'requests_enabled' => true,
    ]);

    expect($data['author_mode'])->toBe(ReviewAuthorMode::Customers)
        ->and($data['publish_mode'])->toBe(ReviewPublishMode::Instant)
        ->and($data['edit_window_minutes'])->toBe(30)
        ->and($data['stop_words'])->toBe(['Спам', 'мусор'])
        ->and($data['reject_reasons'])->toBe(['Повтор'])
        ->and($data['requests_since'])->not->toBeNull();

    reviewSettings(['enabled' => true, 'requests_enabled' => true]);
    expect($mutate(['requests_enabled' => true]))->not->toHaveKey('requests_since')
        ->and($mutate(['enabled' => true]))->not->toHaveKey('requests_since')
        ->and(fn () => $mutate(['reject_reasons' => str_repeat('я', 191)]))->toThrow(ValidationException::class)
        ->and($mutate(['reject_reasons' => str_repeat('я', 190)])['reject_reasons'])->toHaveCount(1)
        ->and(fn () => $mutate(['reject_reasons' => ' ']))->toThrow(ValidationException::class)
        ->and(fn () => $mutate(['stop_words' => implode("\n", range(1, 201))]))->toThrow(ValidationException::class);
});

it('moves the start of the reminders when reviews as a whole are switched on again (RV-26)', function (): void {
    $mutate = fn (array $data): array => Closure::bind(fn (): array => $this->mutateFormDataBeforeSave($data), new ManageReviewSettings, ManageReviewSettings::class)();

    reviewSettings(['enabled' => false, 'requests_enabled' => true, 'requests_since' => '2026-01-01T00:00:00+00:00']);
    $this->freezeSecond();

    expect($mutate(['enabled' => true])['requests_since'])->toBe(now()->toIso8601String())
        // Reminders still off: nothing acts, nothing moves.
        ->and($mutate(['enabled' => true, 'requests_enabled' => false]))->not->toHaveKey('requests_since');
});

it('journals a save of a settings page without the values (RB-12)', function (string $page, AuditAction $action): void {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test($page)->call('save')->assertHasNoFormErrors();

    expect(AdminAuditEntry::query()->where('action', $action->value)->firstOrFail()->data)->toBeNull()
        ->and($action->label())->not->toBe($action->value);
})->with([
    [LiveReviewSettings::class, AuditAction::ReviewSettingsChanged],
    [LiveDiscountSettings::class, AuditAction::DiscountSettingsChanged],
]);

it('labels every journal action of stage 27 (RB-12)', function (): void {
    foreach (AuditAction::cases() as $action) {
        expect($action->label())->not->toBe($action->value);
    }
});

it('offers the review Telegram events only while their features are on (NF-89, RV-25, RV-26)', function (): void {
    $events = fn (): array => array_map(fn (CustomerTelegramEvent $event): string => $event->value, app(CustomerTelegramPreferences::class)->switchable());

    expect($events())->not->toContain('review_status', 'review_reply', 'review_request');

    reviewSettings(['enabled' => true]);
    expect($events())->toContain('review_status', 'review_reply')->not->toContain('review_request');

    reviewSettings(['requests_enabled' => true]);
    expect($events())->toContain('review_request');
});

// ------------------------------------------------------------------ rights (NF-90)

it('adds the rights of section 38 and gives «Менеджер» only its four (NF-90)', function (): void {
    $all = ['reviews.view', 'reviews.moderate', 'reviews.reply', 'reviews.delete', 'reviews.export',
        'discount_rules.view', 'discount_rules.create', 'discount_rules.update', 'discount_rules.delete',
        'settings.reviews.view', 'settings.reviews.update', 'settings.discounts.view', 'settings.discounts.update'];
    $granted = ['reviews.view', 'reviews.moderate', 'reviews.reply', 'discount_rules.view'];
    $manager = Role::query()->where('code', 'manager')->firstOrFail();

    expect(PermissionRegistry::all())->toContain(...$all)
        ->and(PermissionRegistry::managerDefaults())->toContain(...$granted)
        ->and(array_values(array_intersect($manager->storedPermissions(), $all)))->toEqualCanonicalizing($granted)
        ->and(PermissionRegistry::isSensitive('settings.reviews.view'))->toBeTrue()
        ->and(PermissionRegistry::label('reviews.moderate'))->toBe('Отзывы: проверка отзывов')
        ->and(PermissionRegistry::label('discount_rules.view'))->toBe('Автоскидки: просмотр')
        ->and(PermissionRegistry::label('settings.discounts.update'))->toBe('Настройки: автоскидки: изменение');
});

it('grants only the missing rows to the system role and keeps a customised role (NF-90)', function (): void {
    $migration = require database_path('migrations/2026_12_24_100001_grant_manager_stage27_permissions.php');
    $manager = Role::query()->where('code', 'manager')->firstOrFail();
    DB::table('role_permissions')->where('role_id', $manager->id)->whereIn('permission', ['orders.update', 'reviews.reply'])->delete();
    $before = (int) DB::table('roles')->where('id', $manager->id)->value('permissions_version');

    $migration->up();
    $migration->up();

    expect($manager->fresh()->storedPermissions())->toContain('reviews.reply')
        ->not->toContain('orders.update')
        ->and((int) DB::table('roles')->where('id', $manager->id)->value('permissions_version'))->toBe($before + 1);
});

// ------------------------------------------------------------------ tables and models (NF-94)

it('has the tables and columns of section 38 (RV-31, DS-25)', function (string $table, array $columns): void {
    expect(Schema::hasColumns($table, $columns))->toBeTrue();
})->with([
    ['reviews', ['uuid', 'product_id', 'variant_id', 'variant_label', 'customer_id', 'order_id', 'author_key', 'author_name', 'rating', 'body', 'status', 'flags', 'verified_purchase', 'reject_reason', 'reject_comment', 'reply', 'replied_by_user_id', 'replied_at', 'moderated_by_user_id', 'moderated_at', 'published_at', 'edited_at', 'resubmitted', 'consent_at']],
    ['review_photos', ['review_id', 'path', 'thumb_path', 'width', 'height', 'sort']],
    ['review_events', ['review_id', 'user_id', 'action', 'reason', 'created_at']],
    ['review_request_optouts', ['email_key', 'created_at']],
    ['discount_rules', ['name', 'public_name', 'is_active', 'archived_at', 'type', 'value', 'buy_qty', 'max_repeats', 'scope', 'include_subcategories', 'min_subtotal', 'min_qty', 'channels', 'starts_at', 'ends_at', 'priority', 'stackable', 'combines_with_promo', 'applies_to_discounted', 'max_discount', 'show_hint']],
    ['discount_rule_targets', ['discount_rule_id', 'target_type', 'target_id', 'target_value']],
    ['discount_rule_group', ['discount_rule_id', 'customer_group_id']],
    ['order_discounts', ['order_id', 'discount_rule_id', 'name', 'type', 'value', 'amount', 'position']],
    ['orders', ['auto_discount', 'completed_at', 'review_request_allowed', 'review_request_sent_at']],
    ['order_items', ['auto_discount']],
    ['products', ['reviews_count', 'rating_sum']],
    ['customers', ['review_requests']],
]);

it('indexes reviews, reminders and the statistics of rules (RV-31, DS-21, DS-25)', function (): void {
    $indexes = fn (string $table): array => array_map(fn (array $index): string => implode(',', $index['columns']), Schema::getIndexes($table));

    expect($indexes('reviews'))->toContain('product_id,author_key', 'product_id,status,published_at', 'status,created_at', 'customer_id')
        ->and($indexes('orders'))->toContain('review_request_sent_at,completed_at')
        ->and($indexes('discount_rules'))->toContain('is_active,priority')
        ->and($indexes('order_discounts'))->toContain('discount_rule_id,order_id');
});

it('rolls the stage 27 migrations back and applies them again (NF-94)', function (): void {
    $migrations = array_map(
        fn (string $name): object => require database_path($name.'.php'),
        ['migrations/2026_12_24_100001_grant_manager_stage27_permissions', 'migrations/2026_12_24_100002_add_stage27_columns_to_orders',
            'migrations/2026_12_24_100003_add_stage27_columns_to_items_products_customers', 'migrations/2026_12_24_100004_create_review_tables',
            'migrations/2026_12_24_100005_create_discount_tables',
            // Stage 30 indexes `orders.completed_at`, so it goes first on the way down.
            'migrations/2026_12_27_100004_add_stage30_columns'],
    );

    foreach (array_reverse($migrations) as $migration) {
        $migration->down();
    }

    expect(Schema::hasColumn('orders', 'completed_at'))->toBeFalse()
        ->and(Schema::hasColumn('order_items', 'auto_discount'))->toBeFalse()
        ->and(Schema::hasColumn('products', 'rating_sum'))->toBeFalse()
        ->and(Schema::hasColumn('customers', 'review_requests'))->toBeFalse()
        ->and(Schema::hasTable('reviews'))->toBeFalse()
        ->and(Schema::hasTable('discount_rules'))->toBeFalse();

    foreach ($migrations as $migration) {
        $migration->up();
    }

    expect(Schema::hasColumns('orders', ['auto_discount', 'completed_at']))->toBeTrue()
        ->and(Schema::hasTable('order_discounts'))->toBeTrue();
})->skip(fn (): bool => Schema::getConnection()->getDriverName() !== 'sqlite', 'DDL commits the test transaction on MySQL; checked there by migrate:rollback.');

it('gives new rows the defaults and keeps the service fields out of mass assignment (NF-93, NF-94)', function (): void {
    $order = Order::factory()->create();
    $product = Product::factory()->create();

    expect($order->auto_discount)->toBe('0.00')
        ->and($order->refresh()->auto_discount)->toBe('0.00')
        ->and($order->completed_at)->toBeNull()
        ->and($order->review_request_allowed)->toBeFalse()
        ->and([$product->reviews_count, $product->refresh()->rating_sum])->toBe([0, 0])
        ->and((new OrderItem)->auto_discount)->toBe('0.00')
        ->and(Customer::factory()->create()->refresh()->review_requests)->toBeNull();

    foreach (['auto_discount', 'completed_at', 'review_request_allowed', 'review_request_sent_at'] as $column) {
        expect((new Order)->isFillable($column))->toBeFalse();
    }

    expect((new OrderItem)->isFillable('auto_discount'))->toBeFalse()
        ->and((new Product)->isFillable('reviews_count'))->toBeFalse()
        ->and((new Product)->isFillable('rating_sum'))->toBeFalse()
        ->and((new Customer)->isFillable('review_requests'))->toBeFalse()
        ->and((new Review)->getFillable())->toBe(['rating', 'body'])
        ->and((new DiscountRule)->isFillable('archived_at'))->toBeFalse();
});

it('stores a review with its photos and journal and removes them with it (RV-31)', function (): void {
    $review = Review::factory()->published()->verified()->create(['flags' => ['link']]);
    ReviewPhoto::factory()->create(['review_id' => $review->id]);
    ReviewEvent::factory()->create(['review_id' => $review->id]);

    expect($review->refresh()->status)->toBe(ReviewStatus::Published)
        ->and($review->uuid)->not->toBeEmpty()
        ->and($review->flags)->toBe(['link'])
        ->and($review->product->reviews)->toHaveCount(1)
        ->and($review->photos)->toHaveCount(1)
        ->and($review->events)->toHaveCount(1);

    $review->delete();
    expect(ReviewPhoto::query()->count())->toBe(0)
        ->and(ReviewEvent::query()->count())->toBe(0);
});

it('allows one review of a product per author (RV-09)', function (): void {
    $review = Review::factory()->create(['author_key' => 'c:1']);

    expect(fn () => Review::factory()->create(['product_id' => $review->product_id, 'author_key' => 'c:1']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('keeps one refusal per e-mail key (RV-27)', function (): void {
    ReviewRequestOptout::factory()->create(['email_key' => 'k']);

    expect(fn () => ReviewRequestOptout::factory()->create(['email_key' => 'k']))->toThrow(UniqueConstraintViolationException::class);
});

it('stores a rule with targets and groups and picks the rules in force (DS-02, DS-25)', function (): void {
    $rule = DiscountRule::factory()->nthItem()->active()->create(['channels' => ['web']]);
    DiscountRuleTarget::factory()->create(['discount_rule_id' => $rule->id]);
    $rule->groups()->attach(CustomerGroup::retail());

    expect($rule->refresh()->type)->toBe(DiscountRuleType::NthItem)
        ->and($rule->buy_qty)->toBe(2)
        ->and($rule->value)->toBe('100.00')
        ->and($rule->channels)->toBe(['web'])
        ->and($rule->targets)->toHaveCount(1)
        ->and($rule->groups)->toHaveCount(1);

    DiscountRule::factory()->create();
    DiscountRule::factory()->archived()->create();
    DiscountRule::factory()->active()->create(['starts_at' => now()->addDay()]);
    DiscountRule::factory()->active()->create(['ends_at' => now()->subSecond()]);

    expect(DiscountRule::query()->effective()->pluck('id')->all())->toBe([$rule->id]);
});

it('keeps the snapshot of an applied rule when the rule is deleted (DS-18)', function (): void {
    $rule = DiscountRule::factory()->create();
    $snapshot = OrderDiscount::factory()->create(['discount_rule_id' => $rule->id]);
    $order = $snapshot->order;

    $rule->delete();
    expect($snapshot->refresh()->discount_rule_id)->toBeNull()
        ->and($order->discounts)->toHaveCount(1)
        ->and($order->discounts[0]->amount)->toBe('100.00');

    $order->forceDelete();
    expect(OrderDiscount::query()->count())->toBe(0);
});

it('has the new enum cases with labels (RV-05, DS-12, RV-30)', function (): void {
    expect(VerificationPurpose::Review->label())->toBe('Отзыв о товаре')
        ->and(PhoneVerificationPurpose::Review->label())->toBe('Отзыв о товаре')
        ->and(PromoFailure::AutoDiscountBetter->value)->toBe('auto_discount_better')
        ->and(ExportType::Reviews->label())->toBe('Отзывы');
});

// ------------------------------------------------------------------ completion time (RV-26)

it('writes the completion time of an order whatever the switches say (RV-26, NF-89)', function (): void {
    $this->freezeSecond();
    $order = editableOrder([[sellable(), 1]]);
    $service = app(OrderService::class);

    $service->changeStatus($order, OrderStatus::Confirmed);
    expect($order->refresh()->completed_at)->toBeNull();

    $service->changeStatus($order, OrderStatus::Ready);
    $service->changeStatus($order, OrderStatus::Completed);

    expect(app(ReviewSettings::class)->enabled)->toBeFalse()
        ->and($order->refresh()->completed_at?->toDateTimeString())->toBe(now()->toDateTimeString());
});

it('writes the completion time of a bought reservation and not of a cancelled one (RV-26)', function (): void {
    $this->freezeSecond();
    $bought = editableOrder([[sellable(), 1]], OrderType::Reservation, ['reserved_until' => now()->addDay()]);
    $cancelled = editableOrder([[sellable(), 1]], OrderType::Reservation, ['reserved_until' => now()->addDay()]);
    $service = app(OrderService::class);

    $service->changeStatus($bought, OrderStatus::Completed);
    $service->changeStatus($cancelled, OrderStatus::Cancelled);

    expect($bought->refresh()->completed_at)->not->toBeNull()
        ->and($cancelled->refresh()->completed_at)->toBeNull();
});

// ------------------------------------------------------------------ nothing changes after migrate (NF-89)

it('shows nothing new on the product page, cart and checkout and reads none of the new tables (NF-89)', function (): void {
    $product = sellable();
    $cart = cartWith($product);
    // Rows prepared in advance must not surface while the switches are off.
    Review::factory()->published()->create(['product_id' => $product->id, 'body' => 'ОТЗЫВМАРКЕР']);
    DiscountRule::factory()->active()->create(['public_name' => 'СКИДКАМАРКЕР']);

    // The counts of the pages before the stage, on warm caches.
    foreach ([[route('product.show', $product->slug), 8], [route('cart'), 10], [route('checkout'), 16]] as [$url, $count]) {
        $this->withCookie('cart', $cart->token)->get($url)->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $html = $this->withCookie('cart', $cart->token)->get($url)->assertOk()->getContent();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        expect($queries)->toHaveCount($count, $url)
            ->and(preg_grep('/["`](reviews|review_photos|review_events|review_request_optouts|discount_rules|discount_rule_targets|discount_rule_group|order_discounts)["`]/', $queries))->toBe([], $url)
            ->and($html)->not->toContain('ОТЗЫВМАРКЕР', 'СКИДКАМАРКЕР', 'aggregateRating', 'id="reviews"', 'Отзывы', 'Напомнить оценить покупку');
    }
});

it('creates an order without discounts while the switches are off (NF-89)', function (): void {
    $product = sellable();
    DiscountRule::factory()->active()->create();

    $order = app(OrderService::class)->createFromCart(cartWith($product), checkoutData())->refresh();

    expect($order->auto_discount)->toBe('0.00')
        ->and($order->total)->toBe($order->items_total)
        ->and($order->items->first()->auto_discount)->toBe('0.00')
        ->and($order->discounts)->toHaveCount(0);
});

// ------------------------------------------------------------------ shop:doctor (NF-94)

it('reports the state of reviews, reminders, upload limits and discounts (NF-94)', function (): void {
    expect(stage27Check('reviews')->value)->toBe('выключен')
        ->and(stage27Check('review_requests')->value)->toBe('выключен')
        ->and(stage27Check('review_uploads')->value)->toBe('выключен')
        ->and(stage27Check('discounts')->value)->toBe('выключен; действующих правил: 0');

    reviewSettings(['enabled' => true, 'requests_enabled' => true, 'photos_enabled' => true]);
    Review::factory()->create();
    DiscountRule::factory()->active()->create();
    $discounts = app(DiscountSettings::class);
    $discounts->enabled = true;
    $discounts->save();

    expect(stage27Check('reviews')->value)->toBe('включены, на проверке: 1')
        ->and(stage27Check('review_requests')->value)->toBe('ни разу')
        ->and(stage27Check('review_uploads')->value)->toStartWith('post_max_size=')
        ->and(stage27Check('discounts')->value)->toBe('действующих правил: 1');
});
