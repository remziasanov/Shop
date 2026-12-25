<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/reviews.php';
require_once __DIR__.'/../../Support/discounts.php';
require_once __DIR__.'/../../Support/promo.php';
require_once __DIR__.'/../../Support/variants.php';
require_once __DIR__.'/../../Support/order_edit.php';
require_once __DIR__.'/../../Support/manual_order.php';
require_once __DIR__.'/../../Support/reports.php';
require_once __DIR__.'/../../Support/notifications.php';
require_once __DIR__.'/../../Support/storefront_sales.php';
require_once __DIR__.'/../../Support/telegram_miniapp.php';
require_once __DIR__.'/../../Support/group_prices.php';
require_once __DIR__.'/../../Support/blog.php';
require_once __DIR__.'/../../Support/home.php';
require_once __DIR__.'/../../Support/payments.php';
require_once __DIR__.'/../../Support/telegram.php';
require_once __DIR__.'/../../Support/stock_journal.php';
require_once __DIR__.'/../../Support/stocktaking.php';
require_once __DIR__.'/../../Support/customers.php';

use App\Enums\AuditAction;
use App\Enums\BlogPostStatus;
use App\Enums\CategoryAccessMode;
use App\Enums\DiscountFloor;
use App\Enums\DiscountRuleType;
use App\Enums\ExportType;
use App\Enums\OrderChangeKind;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\PriceChangeSource;
use App\Enums\PriceRuleAction;
use App\Enums\PriceRuleScope;
use App\Enums\PromoFailure;
use App\Enums\PromoLinkTargetType;
use App\Enums\PromoScope;
use App\Enums\ReceivingCostMode;
use App\Enums\ReportDimension;
use App\Enums\ReturnState;
use App\Enums\ReviewStatus;
use App\Enums\StockDocumentStatus;
use App\Enums\StockMovementReason;
use App\Enums\StorefrontSection;
use App\Exceptions\ReturnException;
use App\Exceptions\StockOperationException;
use App\Filament\Pages\Settings\ManageReviewSettings;
use App\Filament\Resources\Blog\BlogPosts\BlogPostResource;
use App\Filament\Resources\Blog\BlogPosts\Pages\CreateBlogPost;
use App\Filament\Resources\Blog\BlogPosts\Pages\EditBlogPost;
use App\Filament\Resources\Blog\BlogRubrics\Pages\CreateBlogRubric;
use App\Filament\Resources\Categories\Pages\EditCategory;
use App\Filament\Resources\Collections\Pages\CreateCollection;
use App\Filament\Resources\DiscountRules\Pages\ViewDiscountRule;
use App\Filament\Resources\MenuItems\Pages\CreateMenuItem;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\PromoLinks\Pages\CreatePromoLink;
use App\Filament\Resources\Reviews\Pages\ListReviews;
use App\Filament\Resources\Reviews\Pages\ViewReview;
use App\Filament\Resources\Reviews\ReviewResource;
use App\Filament\Resources\StockMovements\StockMovementResource;
use App\Filament\Resources\StockReceipts\StockReceiptResource;
use App\Jobs\GenerateSitemap;
use App\Jobs\SendCustomerTelegramMessage;
use App\Jobs\SendMailNotification;
use App\Jobs\SendOrderReturnMail;
use App\Jobs\SendTelegramNotification;
use App\Livewire\Storefront\CartPage;
use App\Livewire\Storefront\CheckoutForm;
use App\Mail\NewReviewShopMail;
use App\Mail\OrderPlacedCustomerMail;
use App\Mail\OrderStatusChangedCustomerMail;
use App\Mail\ReviewAuthorMail;
use App\Mail\ReviewRequestMail;
use App\Models\AdminAuditEntry;
use App\Models\BlogPost;
use App\Models\BlogRubric;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Collection;
use App\Models\CustomerGroup;
use App\Models\CustomerNotification;
use App\Models\DiscountRule;
use App\Models\IndexNowUrl;
use App\Models\Order;
use App\Models\OrderChange;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\Page;
use App\Models\PriceHistory;
use App\Models\PriceRule;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\PromoRedemption;
use App\Models\ReportDailyProduct;
use App\Models\ReportDailySale;
use App\Models\Review;
use App\Models\ReviewRequestOptout;
use App\Models\StockMovement;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\Access\CatalogAccess;
use App\Services\Cart\CartPricing;
use App\Services\Cart\CartPricingResult;
use App\Services\Cart\CartService;
use App\Services\Catalog\CatalogVersion;
use App\Services\Collections\CollectionRules;
use App\Services\Collections\Collections;
use App\Services\Content\ContentRunner;
use App\Services\Customers\CustomerAnonymizer;
use App\Services\Customers\OrderLinker;
use App\Services\Discounts\DiscountRulePreview;
use App\Services\Discounts\DiscountRuleSaver;
use App\Services\Discounts\DiscountRuleStats;
use App\Services\Export\ExportManager;
use App\Services\Import\ImportReader;
use App\Services\Orders\OrderEditor;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentSummary;
use App\Services\Pricing\GroupPriceRecalculator;
use App\Services\Reports\SalesReportBuilder;
use App\Services\Returns\RefundMark;
use App\Services\Returns\ReturnService;
use App\Services\Reviews\ReviewLinks;
use App\Services\Reviews\ReviewModeration;
use App\Services\Sales\CheckoutMethods;
use App\Services\Seo\SitemapGenerator;
use App\Services\Stock\StockJournalPruner;
use App\Services\Stock\StockService;
use App\Services\Telegram\MiniApp\TelegramStartParamResolver;
use App\Services\Warehouse\ReceiptFileParser;
use App\Services\Warehouse\ReceivingService;
use App\Services\Warehouse\StocktakeService;
use App\Services\Warehouse\WarehousePdfRenderer;
use App\Settings\CatalogSettings;
use App\Settings\MarketingSettings;
use App\Settings\NotificationSettings;
use App\Support\Money;
use App\Support\OrderDiscountLines;
use App\Support\TelegramMode;
use Filament\Forms\Components\Builder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\ImportFiles;

/**
 * Acceptance scenarios 37…40 of TZ section 14 (version 3.2), step by step. Mini App, themes and phones are also
 * checked by hand (docs/PROGRESS.md).
 */
beforeEach(function (): void {
    sales(['stock_tracking' => true, 'allow_backorder' => false, 'min_order_amount' => 0]);
    $this->travelTo(now()->startOfDay()->addHours(12));
});

/**
 * The SQL of one GET of the page, on warm caches.
 *
 * @return list<string>
 */
function v32Queries(object $test, string $url): array
{
    $test->get($url)->assertOk();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $test->get($url)->assertOk();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return $queries;
}

/** @return list<string> the queries on the tables of the stage */
function v32StageQueries(array $queries): array
{
    return array_values(preg_grep('/["`](reviews|review_photos|review_events|review_request_optouts|discount_rules|discount_rule_targets|discount_rule_group|order_discounts)["`]/', $queries));
}

/** @return array<string, mixed>|null the JSON-LD node of the page that carries the rating */
function v32Rating(string $html): ?array
{
    preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $m);

    foreach ($m[1] as $json) {
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        foreach (array_is_list($data) ? $data : [$data] as $node) {
            if (isset($node['aggregateRating'])) {
                return $node;
            }
        }
    }

    return null;
}

/** A JPEG with an EXIF block holding a «geotag». */
function v32GeoJpeg(): UploadedFile
{
    $image = imagecreatetruecolor(1600, 800);
    ob_start();
    imagejpeg($image);
    $jpeg = (string) ob_get_clean();
    $payload = "Exif\0\0".'GPSMARKER';

    return UploadedFile::fake()->createWithContent('gps.jpg', substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($payload) + 2).$payload.substr($jpeg, 2));
}

/** PHP code renamed to `.jpg`: a real upload, so the type is read from the content. */
function v32Script(): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'v32');
    file_put_contents($path, '<?php echo 1;');

    return new UploadedFile($path, 'shell.jpg', 'image/jpeg', null, true);
}

/** A request of a storefront visitor: the guard of the admin steps is forgotten. */
function v32Visitor(object $test): void
{
    nextRequest();
    $test->flushSession();
}

/** Moves a request through the statuses, as a manager does. */
function v32Complete(Order $order, User $actor): void
{
    $service = app(OrderService::class);

    foreach ([OrderStatus::Shipped, OrderStatus::Completed] as $status) {
        $service->changeStatus($order->refresh(), $status, $actor);
    }
}

function v32Submit(object $test, string $slug, array $overrides = []): TestResponse
{
    return $test->post(route('reviews.store', $slug), reviewBody($overrides));
}

it('runs scenario 37: bought, rated, answered — and everything the switches turn on', function (): void {
    Mail::fake();
    Storage::fake('public');
    Storage::fake('local');
    notif();

    $size = optionWith('Размер', ['S', 'M']);
    $shirt = variantCard(['name' => 'Футболка'], $size);
    $medium = variantOf($shirt, [$size->values[1]], ['stock_qty' => 20]);
    $url = route('product.show', $shirt->slug);
    $category = route('catalog.category', $shirt->category->slug);
    $manager = User::factory()->manager()->create(['name' => 'Менеджер Тестов']);
    $admin = User::factory()->admin()->create();

    // Step 1: after the update nothing appears and nothing is asked of the database.
    expect($this->get($url)->assertOk()->getContent())->not->toContain('id="reviews"', 'aggregateRating', 'data-rating-link')
        ->and(v32StageQueries(v32Queries($this, $url)))->toBe([]);
    v32Submit($this, $shirt->slug)->assertNotFound();
    $this->actingAs($admin)->get(ReviewResource::getUrl())->assertForbidden();
    expect(ReviewResource::canAccess())->toBeFalse();

    // Step 2: the administrator switches the reviews on with the defaults and allows photos.
    reviewsOn(['photos_enabled' => true]);
    v32Visitor($this);
    $this->get($url)->assertOk()->assertSee(__('reviews.state.buyers_only'))->assertDontSee('data-review-form', false);
    v32Submit($this, $shirt->slug)->assertForbidden();

    // Step 3: Anna sees the form once her order is completed.
    $anna = makeCustomer(['name' => 'Анна Петрова', 'email' => 'anna@example.com', 'phone' => '+79000001111']);
    $order = variantOrder(OrderType::Order, $shirt, $medium, 1);
    // The snapshot of the variant, as checkout writes it.
    $order->items()->update(['variant_label' => 'Размер: M']);
    $order->forceFill(['customer_id' => $anna->id, 'customer_email' => $anna->email, 'status' => OrderStatus::Confirmed])->save();
    signInCustomer($this, $anna);
    $this->get($url)->assertSee('Отзыв можно оставить после получения заказа')->assertDontSee('data-review-form', false);
    v32Complete($order, $manager);
    nextRequest();
    $this->get($url)->assertSee('data-review-form', false);

    // Step 4: the file that is no picture stops the whole review; the typed text stays in the form.
    $text = 'Отлично сидит <script>alert(1)</script> подробности на example.com';
    v32Submit($this, $shirt->slug, ['rating' => 4, 'body' => $text, 'photos' => [v32GeoJpeg(), v32Script()]])
        ->assertSessionHasErrors('photos.1')->assertSessionHasInput('body', $text);
    expect(session('errors')->first('photos.1'))->toContain('Фото 2')
        ->and(Review::query()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles('reviews'))->toBe([]);

    // Step 5: without it the review is taken and waits for moderation; only its author sees it.
    v32Submit($this, $shirt->slug, ['rating' => 4, 'body' => $text, 'photos' => [v32GeoJpeg()], 'status' => 'published'])
        ->assertSessionHas('review_status', __('reviews.thanks.pending'));
    $review = Review::query()->sole();
    expect($review->status)->toBe(ReviewStatus::Pending);
    $this->get($url)->assertSee('Ожидает проверки');
    v32Submit($this, $shirt->slug)->assertSessionHas('review_status', 'Вы уже оставили отзыв на этот товар');
    expect(Review::query()->count())->toBe(1);
    v32Visitor($this);
    $this->get($url)->assertDontSee(['Ожидает проверки', 'Отлично сидит']);
    Mail::assertSent(NewReviewShopMail::class, 1);
    Mail::assertSent(NewReviewShopMail::class, fn (NewReviewShopMail $mail): bool => $mail->hasTo('shop@example.com')
        && ! str_contains($mail->render(), 'Анна') && ! str_contains($mail->render(), 'anna@example.com') && ! str_contains($mail->render(), '+7900'));

    // Step 6: the manager opens «На проверке» and answers and publishes at once.
    $this->actingAs($manager);
    Livewire::test(ListReviews::class)->assertSet('activeTab', 'pending')->assertCanSeeTableRecords([$review])
        ->assertSee(['Покупка подтверждена', 'Ссылка в тексте']);
    Livewire::test(ViewReview::class, ['record' => $review->id])
        ->callAction('reply_publish', ['reply' => 'Спасибо, носите с удовольствием!'])
        ->assertHasNoActionErrors();
    expect($review->refresh()->status)->toBe(ReviewStatus::Published);

    // Step 7: the product page, the listing and the markup.
    v32Visitor($this);
    $html = $this->get($url)->assertOk()->getContent();
    expect($html)->toContain('Анна П.', 'Покупка подтверждена', 'Купленный вариант: Размер: M', '&lt;script&gt;alert(1)&lt;/script&gt;', 'Ответ магазина', 'Спасибо, носите с удовольствием!', '4,0', '1 отзыв', 'data-rating-link')
        ->not->toContain('<script>alert(1)</script>', 'Менеджер Тестов');
    $photo = $review->photos()->sole();
    expect($html)->toContain(basename($photo->thumb_path))
        ->and(Storage::disk('public')->get($photo->path))->not->toContain('GPSMARKER', 'Exif');
    expect($this->get($category)->getContent())->toContain('data-card-rating', '1 отзыв');
    $node = v32Rating($html);
    expect((float) $node['aggregateRating']['ratingValue'])->toBe(4.0)
        ->and((int) $node['aggregateRating']['reviewCount'])->toBe(1)
        ->and($node['review'])->toHaveCount(1)
        ->and($node['review'][0]['author']['name'])->toBe('Анна П.');
    // One letter about the publication and one about the reply, both recorded in the cabinet.
    Mail::assertQueued(ReviewAuthorMail::class, fn (ReviewAuthorMail $mail): bool => $mail->event === 'reply');
    expect(Mail::queued(ReviewAuthorMail::class, fn (ReviewAuthorMail $mail): bool => $mail->event === 'reply'))->toHaveCount(1)
        ->and(CustomerNotification::query()->where('customer_id', $anna->id)->count())->toBe(2);

    // Step 8: the second buyer's 1 star is rejected; the manager can neither delete it nor change the rating.
    $boris = makeCustomer(['name' => 'Борис Кузнецов', 'email' => 'boris@example.com']);
    boughtOrder($shirt, $boris);
    signInCustomer($this, $boris);
    v32Submit($this, $shirt->slug, ['rating' => 1, 'body' => 'Ерунда, а не футболка.']);
    $second = Review::query()->where('customer_id', $boris->id)->sole();
    v32Visitor($this);
    $this->actingAs($manager);
    Livewire::test(ViewReview::class, ['record' => $second->id])
        ->assertActionHidden('delete_review')
        ->callAction('reject', ['reason' => 'Оскорбления или ненормативная лексика']);
    expect($second->refresh()->status)->toBe(ReviewStatus::Rejected)
        ->and(ReviewResource::canEdit($second))->toBeFalse()
        ->and(fn () => app(ReviewModeration::class)->delete($second, $manager))->toThrow(AuthorizationException::class)
        ->and(Review::query()->whereKey($second->id)->exists())->toBeTrue()
        ->and($shirt->refresh()->rating_sum)->toBe(4)->and($shirt->reviews_count)->toBe(1);
    v32Visitor($this);
    $this->get($url)->assertDontSee('Ерунда');
    expect(Mail::queued(ReviewAuthorMail::class, fn (ReviewAuthorMail $mail): bool => $mail->reviewId === $second->id && $mail->event === 'rejected'))->toHaveCount(1)
        ->and((new ReviewAuthorMail($second->id, 'rejected'))->render())->toContain('Оскорбления или ненормативная лексика');

    // Step 9: hidden — no reviews anywhere; restored — as before.
    $moderation = app(ReviewModeration::class);
    $moderation->hide($review->refresh(), $manager, 'Повтор');
    v32Visitor($this);
    $html = $this->get($url)->assertSee('Отзывов пока нет')->getContent();
    expect(v32Rating($html))->toBeNull()
        ->and($this->get($category)->getContent())->not->toContain('data-card-rating');
    $moderation->restore($review->refresh(), $manager);
    $html = $this->get($url)->assertSee('Спасибо, носите с удовольствием!')->getContent();
    expect((float) v32Rating($html)['aggregateRating']['ratingValue'])->toBe(4.0)
        ->and($this->get($category)->getContent())->toContain('data-card-rating', '1 отзыв');

    // Step 10: a guest without registration rates by the link of the «Выполнен» letter.
    $guestOrder = variantOrder(OrderType::Order, $shirt, $medium, 1);
    $guestOrder->forceFill(['customer_email' => 'guest@example.com', 'customer_name' => 'Пётр Иванов', 'status' => OrderStatus::Confirmed, 'total' => '7777.00'])->save();
    v32Complete($guestOrder, $manager);
    v32Visitor($this);
    $link = null;
    Mail::assertSent(OrderStatusChangedCustomerMail::class, function (OrderStatusChangedCustomerMail $mail) use (&$link, $guestOrder): bool {
        if (! $mail->hasTo('guest@example.com') || ! str_contains($html = $mail->render(), '/reviews/order/'.$guestOrder->uuid)) {
            return false;
        }

        preg_match('~href="([^"]*/reviews/order/[^"]+)"~', $html, $m);
        $link = html_entity_decode($m[1]);

        return true;
    });
    $this->get($link.'x')->assertNotFound();
    $this->get($link)->assertOk()->assertSee('Футболка')->assertDontSee([$guestOrder->number, '7777.00', Money::format(777700), 'guest@example.com']);
    $this->post($link, reviewBody(['product_id' => $shirt->id, 'rating' => 5]))->assertSessionHas('review_status');
    $guestReview = Review::query()->where('order_id', $guestOrder->id)->sole();
    expect($guestReview->verified_purchase)->toBeTrue()->and($guestReview->author_name)->toBe('Пётр И.');

    // Step 11: reminders, 7 days, only for those who allowed them.
    $this->actingAs($admin);
    Livewire::test(ManageReviewSettings::class)->fillForm(['requests_enabled' => true, 'request_days' => 7])->call('save')->assertHasNoFormErrors();
    v32Visitor($this);
    $mug = sellable(['name' => 'Кружка']);
    $orders = [];

    foreach ([true, false] as $i => $allowed) {
        $this->travel(2)->minutes();
        $form = Livewire::withCookie('cart', cartWith($mug)->token)->test(CheckoutForm::class)->assertSet('reviewRequest', false);
        $this->travel(10)->seconds();
        resetFormGuard();
        fillCheckout($form, overrides: ['email' => 'buyer'.$i.'@example.com'])->set('reviewRequest', $allowed)->call('submit')->assertHasNoErrors();
        $orders[] = Order::query()->latest('id')->firstOrFail();
        $orders[$i]->forceFill(['status' => OrderStatus::Confirmed])->save();
        v32Complete($orders[$i], $manager);
    }

    expect($orders[0]->refresh()->review_request_allowed)->toBeTrue()->and($orders[1]->refresh()->review_request_allowed)->toBeFalse();
    $this->travel(7)->days();
    $this->travelTo(now()->setTime(12, 35));
    Artisan::call('shop:review-requests');
    Artisan::call('shop:review-requests');

    Mail::assertSent(ReviewRequestMail::class, 1);
    Mail::assertSent(ReviewRequestMail::class, function (ReviewRequestMail $mail) use ($orders): bool {
        $html = $mail->render();

        return $mail->hasTo('buyer0@example.com') && str_contains($html, 'Кружка') && str_contains($html, '/reviews/unsubscribe/'.$orders[0]->uuid);
    });
    v32Visitor($this);
    $this->post(ReviewLinks::unsubscribe($orders[0]), ['List-Unsubscribe' => 'One-Click'])->assertOk();
    expect(ReviewRequestOptout::query()->count())->toBe(1);

    // Step 12: Anna deletes her account; her review, photo and reply go and the rating follows.
    $path = $photo->path;
    app(CustomerAnonymizer::class)->anonymize($anna);
    expect(Review::query()->whereKey($review->id)->exists())->toBeFalse()
        ->and(Storage::disk('public')->exists($path))->toBeFalse()
        ->and($shirt->refresh()->reviews_count)->toBe(0)->and($shirt->rating_sum)->toBe(0);

    // Step 13: the export holds no e-mail and no phone.
    $moderation->publish($guestReview->refresh(), $admin);
    $export = app(ExportManager::class)->request(ExportType::Reviews, [], $admin);
    $reader = new Reader;
    $reader->open(Storage::disk('local')->path((string) $export->file_path));
    $rows = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }
    }

    $reader->close();
    $flat = (string) json_encode($rows, JSON_UNESCAPED_UNICODE);
    expect($flat)->toContain('Футболка', 'Пётр И.')->not->toContain('@example.com', '+7900', '8 (900)');

    // Step 14: the same block inside the Mini App.
    v32Visitor($this);
    $this->withSession([TelegramMode::SESSION_KEY => true])->get($url)->assertOk()->assertSee('id="reviews"', false)->assertSee('Пётр И.');
});

/**
 * The catalogue of scenario 38 and its people.
 *
 * @return array{socks: Product, shirt: Product, sneakers: Product, wholesale: CustomerGroup}
 */
function v32Catalog(): array
{
    $category = Category::factory()->create(['name' => 'Носки']);
    $socks = sellable(['name' => 'Носки', 'base_price' => '250.00', 'stock_qty' => 100]);
    $socks->forceFill(['category_id' => $category->id])->save();
    $shirt = sellable(['name' => 'Футболка', 'base_price' => '1990.00', 'stock_qty' => 100]);
    $sneakers = sellable(['name' => 'Кроссовки', 'base_price' => '4990.00', 'compare_at_price' => '5990.00', 'stock_qty' => 100]);
    PromoCode::factory()->create(['code' => 'SPRING10', 'value' => '10']);
    PromoCode::factory()->create(['code' => 'MINI5', 'value' => '5']);
    $wholesale = CustomerGroup::factory()->create(['name' => 'Опт']);
    gpTier($socks, $wholesale, 1, '150.00');
    gpTier($shirt, $wholesale, 1, '1500.00');

    return ['socks' => $socks->refresh(), 'shirt' => $shirt->refresh(), 'sneakers' => $sneakers, 'wholesale' => $wholesale];
}

/** @param  list<array{0: Product, 1: int}>  $rows */
function v32Cart(array $rows, ?string $code = null): Cart
{
    $cart = Cart::factory()->create();

    foreach ($rows as [$product, $qty]) {
        CartItem::factory()->forProduct($product, $qty)->create(['cart_id' => $cart->id]);
    }

    if ($code !== null) {
        $cart->forceFill(['promo_code' => $code, 'promo_applied_manually' => true])->save();
    }

    return $cart;
}

function v32Pricing(Cart $cart, OrderChannel $channel = OrderChannel::Web): CartPricingResult
{
    return app(CartPricing::class)->for($cart->load('items'), app(CartService::class)->summary($cart), $channel);
}

/** @return array<string, int> rule label => kopecks */
function v32Lines(CartPricingResult $pricing): array
{
    return array_column($pricing->rows(), 'amount', 'label');
}

it('runs scenario 38: a discount without a code — from the cart to the report, to the kopeck', function (): void {
    Mail::fake();
    Storage::fake('local');
    notif();
    reportSettings();
    ['socks' => $socks, 'shirt' => $shirt, 'sneakers' => $sneakers, 'wholesale' => $wholesale] = v32Catalog();
    $admin = User::factory()->admin()->create();

    // Step 1: with the switch off nothing changes and nothing is read.
    $plain = v32Cart([[$socks, 3], [$shirt, 2]]);
    expect(v32Pricing($plain)->discount())->toBe(0);
    $this->withCookie('cart', $plain->token);
    expect(v32StageQueries(v32Queries($this, route('cart'))))->toBe([])
        ->and(v32StageQueries(v32Queries($this, route('checkout'))))->toBe([]);
    $before = promoCheckout($plain, email: 'before@example.com');
    expect($before->auto_discount)->toBe('0.00')->and($before->total)->toBe('4730.00');

    // Step 2: three rules, tried on a sample cart while «Автоматические скидки» is still off (the preview takes the
    // active rules and the unsaved one of the form, DS-24).
    $saver = app(DiscountRuleSaver::class);
    $base = ['is_active' => true, 'scope' => 'all', 'group_ids' => [CustomerGroup::guest()->id, CustomerGroup::retail()->id]];
    $nth = $saver->save(null, $base + ['name' => '2+1 на носки', 'public_name' => '2+1 на носки', 'type' => DiscountRuleType::NthItem->value, 'nth_percent' => 100, 'buy_qty' => 2, 'priority' => 10] + [], $admin);
    $nth = $saver->save($nth, array_merge($saver->formState($nth), ['scope' => PromoScope::Categories->value, 'category_ids' => [$socks->category_id]]), $admin);
    $percent = $saver->save(null, $base + ['name' => '−10 % от 5 000 ₽', 'public_name' => '−10 % от 5 000 ₽', 'type' => 'percent', 'value' => '10', 'min_subtotal' => '5000', 'priority' => 20], $admin);
    $fixed = $saver->save(null, $base + ['name' => '−300 ₽ от 3 000 ₽', 'public_name' => '−300 ₽ от 3 000 ₽', 'type' => 'fixed', 'value' => '300', 'min_subtotal' => '3000', 'priority' => 30, 'combines_with_promo' => true], $admin);

    $items = [['unit' => $socks->id.':0', 'qty' => 3], ['unit' => $shirt->id.':0', 'qty' => 2]];
    $sample = fn () => app(DiscountRulePreview::class)->run($items, CustomerGroup::guest()->id, OrderChannel::Web, now(), null, null, true);
    $preview = $sample();
    expect(array_column($preview['rules'], 'name'))->toBe(['2+1 на носки', '−300 ₽ от 3 000 ₽'])
        ->and(array_column($preview['rows'], 'rest'))->toBe([Money::format(50000), Money::format(368000)])
        ->and(collect($preview['skipped'])->pluck('reason')->implode(' '))->toContain('не набрана сумма')
        ->and($preview['total'])->toBe(Money::format(418000));
    // Nothing is applied in the shop until the general switch is on.
    expect(v32Pricing(v32Cart([[$socks, 3], [$shirt, 2]]))->discount())->toBe(0);
    discountsOn();

    // Step 3: 3 socks and 2 shirts.
    $pricing = v32Pricing(v32Cart([[$socks, 3], [$shirt, 2]]));
    expect(v32Lines($pricing))->toBe(['Скидка «2+1 на носки»' => 25000, 'Скидка «−300 ₽ от 3 000 ₽»' => 30000])
        ->and(473000 - $pricing->discount())->toBe(418000)
        ->and($pricing->hint)->toBe('Добавьте товаров ещё на '.Money::format(27000).' — и получите скидку 10 %');

    // Step 4: the third shirt.
    $pricing = v32Pricing(v32Cart([[$socks, 3], [$shirt, 3]]));
    expect(v32Lines($pricing))->toBe(['Скидка «2+1 на носки»' => 25000, 'Скидка «−10 % от 5 000 ₽»' => 59700])
        ->and(672000 - $pricing->discount())->toBe(587300);

    // Step 5: sneakers with an old price take no «−10 %» but count in the cart sum.
    $pricing = v32Pricing(v32Cart([[$socks, 3], [$shirt, 2], [$sneakers, 1]]));
    expect(v32Lines($pricing))->toBe(['Скидка «2+1 на носки»' => 25000, 'Скидка «−10 % от 5 000 ₽»' => 39800]);

    // Step 6: MINI5 loses, SPRING10 wins.
    $cart = v32Cart([[$socks, 3], [$shirt, 3]], 'MINI5');
    $pricing = v32Pricing($cart);
    expect($pricing->promo?->failure)->toBe(PromoFailure::AutoDiscountBetter)->and($pricing->discount())->toBe(84700);
    Livewire::withCookie('cart', $cart->token)->test(CartPage::class)->assertSee('Промокод MINI5 не применён: автоматическая скидка выгоднее');

    $cart->forceFill(['promo_code' => 'SPRING10'])->save();
    $pricing = v32Pricing($cart);
    expect($pricing->autoDiscount())->toBe(30000)->and($pricing->promoDiscount())->toBe(64200)
        ->and(array_values($pricing->discounts->lines))->toBe([3348, 26652])
        ->and(672000 - $pricing->discount())->toBe(577800);
    Livewire::withCookie('cart', $cart->token)->test(CartPage::class)
        ->assertSee(['Скидка «−300 ₽ от 3 000 ₽»', 'Промокод SPRING10', 'С промокодом действуют не все автоматические скидки — выбран более выгодный вариант']);

    // Step 7: back to MINI5 and order.
    $cart->forceFill(['promo_code' => 'MINI5'])->save();
    $stock = $socks->refresh()->stock_qty;
    $courier = collect(app(CheckoutMethods::class)->allDeliveries())->first(fn ($option) => $option->price > 0);
    $delivery = $courier->priceFor(672000);
    $form = Livewire::withCookie('cart', $cart->token)->test(CheckoutForm::class)->assertSet('shownDiscount', 84700);
    $this->travel(10)->seconds();
    resetFormGuard();
    fillCheckout($form, $courier->key)->call('submit')->assertHasNoErrors();
    $order = Order::query()->latest('id')->firstOrFail()->load(['items', 'discounts']);
    $total = 587300 + $delivery;

    expect($order->total)->toBe(number_format($total / 100, 2, '.', ''))
        ->and($order->auto_discount)->toBe('847.00')
        ->and($order->discounts->pluck('amount')->all())->toBe(['250.00', '597.00'])
        ->and((int) round($order->items->sum(fn ($item): float => (float) $item->auto_discount) * 100))->toBe(84700)
        ->and($order->promo_code)->toBeNull()->and($order->promo_discount)->toBe('0.00')
        ->and(PromoCode::query()->where('code', 'MINI5')->value('usage_count'))->toBe(0)
        ->and($socks->refresh()->stock_qty)->toBe($stock - 3);

    $this->get(route('order.thanks', $order->uuid))->assertOk()->assertSee(['Скидка «2+1 на носки»', 'Скидка «−10 % от 5 000 ₽»', Money::format($total)]);
    Mail::assertSent(OrderPlacedCustomerMail::class, function (OrderPlacedCustomerMail $mail) use ($total): bool {
        $html = $mail->render();

        return str_contains($html, '2+1 на носки') && str_contains($html, Money::format($total));
    });
    $customer = makeCustomer(['email' => 'ivan@example.com']);
    app(OrderLinker::class)->link($customer);
    signInCustomer($this, $customer);
    $this->get(route('customer.orders.show', $order->uuid))->assertOk()->assertSee(['Скидка «2+1 на носки»', Money::format($total)]);
    v32Visitor($this);
    $this->actingAs($admin);
    Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->assertSee(['2+1 на носки', '−10 % от 5 000 ₽']);
    v32Visitor($this);

    // Step 8: the wholesaler gets no discount and sees the wholesale prices.
    $dealer = makeCustomer(['customer_group_id' => $wholesale->id]);
    signInCustomer($this, $dealer);
    $dealerCart = v32Cart([[$socks, 3], [$shirt, 3]]);
    $dealerCart->forceFill(['customer_id' => $dealer->id])->save();
    $this->withCookie('cart', $dealerCart->token)->get(route('cart'))->assertOk()
        ->assertSee(Money::format(495000))->assertDontSee('Скидка «');
    v32Visitor($this);

    // Step 9: a rule of the Telegram channel acts in the Mini App only.
    $telegram = discountRule(['public_name' => 'Только Telegram', 'value' => '50.00', 'channels' => ['telegram'], 'priority' => 1]);
    $account = TelegramAccount::factory()->create();
    $appCart = v32Cart([[$shirt, 1]]);
    $this->withCookie('cart', $appCart->token)->get(route('cart'))->assertOk()->assertDontSee('Только Telegram');
    $this->withSession(tgSession($account))->withCookie('cart', $appCart->token)->get(route('cart'))->assertOk()->assertSee('Только Telegram');
    $saver->setActive($telegram, false, $admin);
    v32Visitor($this);

    // Step 10: «−10 %» is switched off while the second guest stands on the checkout.
    $secondCart = v32Cart([[$socks, 3], [$shirt, 3]]);
    $form = Livewire::withCookie('cart', $secondCart->token)->test(CheckoutForm::class)->assertSet('shownDiscount', 84700);
    $this->travel(10)->seconds();
    resetFormGuard();
    fillCheckout($form, overrides: ['email' => 'second@example.com']);
    $saver->setActive($percent->refresh(), false, $admin);
    $count = Order::query()->count();
    $form->call('submit')->assertRedirect(route('cart'));
    expect(Order::query()->count())->toBe($count)->and(session('cart_changed'))->toBe(['Условия скидки изменились, проверьте заказ']);

    // Step 11: the manager removes one shirt; the contacts alone change nothing; the box clears the discounts.
    $manager = User::factory()->manager()->create();
    $editor = app(OrderEditor::class);
    saveEdit($order, editData($order, ['customerName' => 'Пётр Петров']), $admin);
    expect($order->refresh()->auto_discount)->toBe('847.00')->and($order->total)->toBe(number_format($total / 100, 2, '.', ''));

    $without = withQty($order, $shirt, 2);
    $plan = $editor->preview($order->id, $without, $manager);
    expect($plan->oldAutoDiscount)->toBe(84700)->and($plan->autoDiscount)->toBe(25000);
    saveEdit($order, $without, $manager);
    $order->refresh()->load('discounts');
    expect($order->items_total)->toBe('4730.00')->and($order->auto_discount)->toBe('250.00')
        ->and($order->total)->toBe(number_format((448000 + (int) round((float) $order->delivery_price * 100)) / 100, 2, '.', ''))
        ->and($order->discounts->pluck('amount')->all())->toBe(['250.00', '0.00'])
        ->and($order->discounts->pluck('name')->all())->not->toContain('−300 ₽ от 3 000 ₽')
        ->and(OrderChange::query()->where('order_id', $order->id)->where('field', 'auto_discount')->where('kind', OrderChangeKind::Discount)->exists())->toBeTrue();

    saveEdit($order, editData($order, ['autoDiscounts' => false]), $admin);
    expect($order->refresh()->auto_discount)->toBe('0.00');
    saveEdit($order, editData($order, ['autoDiscounts' => true]), $admin);
    expect($order->refresh()->auto_discount)->toBe('250.00');

    // Step 12: a manual order for a retail buyer; the position with a typed price takes no discount.
    manualOrders();
    $manual = createManual(manualData([manualItem($socks, 3), manualItem($shirt, 1, 180000)], ['manualDiscount' => 10000]), $admin)->load(['items', 'discounts']);
    expect($manual->auto_discount)->toBe('250.00')
        ->and($manual->items->firstWhere('product_id', $shirt->id)->auto_discount)->toBe('0.00')
        ->and($manual->manual_discount)->toBe('100.00');

    // Step 13: the report of the day adds up, the rule card counts its orders, the export has the columns.
    foreach (Order::query()->get() as $sale) {
        if ($sale->status === OrderStatus::New) {
            app(OrderService::class)->changeStatus($sale, OrderStatus::Confirmed, $admin);
        }
    }

    $day = now()->toDateString();
    rebuildDay($day);
    $sales = Order::query()->get();
    $cents = fn (string $column): int => (int) $sales->sum(fn (Order $o): int => (int) round((float) $o->{$column} * 100));
    $discounts = $cents('auto_discount') + $cents('promo_discount') + $cents('manual_discount');
    $totals = dayTotals($day);
    expect($totals['discount'])->toBe($discounts)
        ->and($totals['goods'])->toBe($cents('items_total') - $discounts)
        ->and((int) round((float) ReportDailyProduct::query()->sum('goods_total') * 100))->toBe($totals['goods'])
        ->and((int) round((float) ReportDailySale::query()->where('dimension', ReportDimension::Promo->value)->sum('discount_total') * 100))->toBe($discounts);

    $stats = app(DiscountRuleStats::class)->summary($nth);
    expect($stats['orders'])->toBe(2)->and($stats['discount'])->toBe(50000);
    $this->actingAs($admin);
    Livewire::test(ViewDiscountRule::class, ['record' => $nth->id])->assertSee(['Заказов со скидкой', Money::format(50000)]);

    $export = app(ExportManager::class)->request(ExportType::Orders, [], $admin);
    $rows = array_values(iterator_to_array((new ImportReader)->open(Storage::disk('local')->path((string) $export->file_path), 'Обращения')));
    expect($rows[0])->toContain('Автоскидка заказа', 'Правила скидок')
        ->and(json_encode($rows, JSON_UNESCAPED_UNICODE))->toContain('2+1 на носки');

    // Step 14: the floor at the purchase price.
    discountsOn(DiscountFloor::Cost);
    $socks->forceFill(['cost_price' => '200.00'])->save();
    $socksOnly = v32Cart([[$socks->refresh(), 3]]);
    expect(v32Pricing($socksOnly)->discount())->toBe(15000);
    $checked = app(DiscountRulePreview::class)->run([['unit' => $socks->id.':0', 'qty' => 3]], CustomerGroup::guest()->id, OrderChannel::Web, now(), null, null, true);
    expect($checked['rows'][0]['clipped'])->toBeTrue()->and($checked['rows'][0]['rest'])->toBe(Money::format(60000));

    // Step 15: a rule that is in orders cannot be deleted, only archived.
    expect(fn () => $saver->delete($nth->refresh(), $admin))->toThrow(AuthorizationException::class)
        ->and(OrderDiscountLines::for($order->refresh()))->not->toBe([]);
    $saver->archive($nth, $admin);
    expect($nth->refresh()->archived_at)->not->toBeNull()->and(DiscountRule::query()->whereKey($nth->id)->exists())->toBeTrue();
});

/** Paths waiting for IndexNow, which are then removed. */
function v32Queued(): array
{
    $paths = IndexNowUrl::query()->where('is_queued', true)->orderBy('path')->pluck('path')->all();
    IndexNowUrl::query()->delete();

    return $paths;
}

/** @return list<string> the «@type» of every ld+json object of the page */
function v32Types(string $html): array
{
    preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $m);

    return array_map(fn (string $json): string => (string) (json_decode($json, true)['@type'] ?? ''), $m[1]);
}

function v32Sitemap(): string
{
    $directory = SitemapGenerator::directory();
    File::ensureDirectoryExists($directory);
    app(SitemapGenerator::class)->generate($directory);

    return (string) file_get_contents($directory.'/sitemap.xml');
}

it('runs scenario 39: an article with products from a draft to search', function (): void {
    Cache::flush();
    Storage::fake('public');
    Storage::fake('local');
    config(['shop.sitemap_rebuild_on_change' => true]);
    Carbon::setTestNow('2026-12-24 12:00:00');
    setSettings(MarketingSettings::class, ['indexnow_enabled' => true, 'indexnow_key' => '0123456789abcdef0123456789abcdef']);

    $shoes = Category::factory()->create(['name' => 'Кроссовки', 'slug' => 'krossovki']);
    $sneakers = groupProduct($shoes, 'Кроссовки беговые', ['base_price' => '4990.00', 'compare_at_price' => '5990.00', 'stock_qty' => 5]);
    $socks = groupProduct($shoes, 'Носки спортивные', ['base_price' => '250.00', 'stock_qty' => 5]);
    $closed = Category::factory()->create(['name' => 'Закрытое']);
    $secret = groupProduct($closed, 'Тайный товар', ['base_price' => '777.00', 'stock_qty' => 5]);
    configureGuest([], CategoryAccessMode::AllExcept, [$closed]);
    $wholesale = CustomerGroup::factory()->create(['name' => 'Опт']);
    gpTier($sneakers, $wholesale, 1, '3000.00');
    app(GroupPriceRecalculator::class)->recalculate(Product::query()->pluck('id')->all());
    CatalogVersion::bump();

    // Before the settings change: no blog anywhere.
    $this->get('/blog')->assertNotFound();
    $this->get('/blog/rss.xml')->assertNotFound();
    expect(BlogPostResource::canAccess())->toBeFalse()
        ->and(v32Sitemap())->not->toContain('/blog')
        ->and((string) $this->get('/robots.txt')->getContent())->not->toContain('blog')
        ->and((string) $this->get('/llms.txt')->getContent())->not->toContain('Статьи');

    enableBlog();
    $this->get('/blog')->assertNotFound();
    v32Queued();

    // A writer without `blog.publish`.
    $writer = staffWith(['dashboard.view', 'blog.view', 'blog.create', 'blog.update']);
    $this->actingAs($writer);
    Livewire::test(CreateBlogRubric::class)->fillForm(['name' => 'Советы'])->call('create')->assertHasNoFormErrors();
    $rubric = BlogRubric::query()->sole();

    $blocks = [
        homeBlock('text', ['content' => '<p>Перед товарами</p>']),
        homeBlock('products', ['title' => 'Что взять', 'source' => 'manual', 'product_ids' => [$sneakers->id, $socks->id, $secret->id], 'limit' => 6, 'sort' => 'default']),
        homeBlock('faq', ['title' => 'Вопросы', 'json_ld' => true, 'items' => [
            ['question' => 'Как выбрать размер?', 'answer' => '<p>Измерьте стопу.</p>'],
            ['question' => 'Можно ли вернуть?', 'answer' => '<p>Да.</p>'],
        ]]),
    ];
    $form = [
        'title' => 'Как выбрать кроссовки для бега',
        'rubric_id' => $rubric->id,
        'content' => '<p>Текст <script>alert(1)</script><a href="javascript:alert(1)">ссылка</a> [product 1]</p>',
        'blocks' => $blocks,
    ];

    Livewire::test(CreateBlogPost::class)->fillForm($form)
        ->set('data.new_cover', [UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')])
        ->call('create')->assertHasFormErrors(['new_cover']);
    expect(BlogPost::query()->count())->toBe(0);

    Livewire::test(CreateBlogPost::class)->fillForm($form)
        ->set('data.new_cover', [v32GeoJpeg()])
        ->set('data.status', 'published')
        ->call('create')->assertHasNoFormErrors();
    $post = BlogPost::query()->sole();
    $slug = $post->slug;

    foreach ($post->coverFiles() as $file) {
        Storage::disk('public')->assertExists($file);
        expect((string) Storage::disk('public')->get($file))->not->toContain('GPSLatitude')->not->toContain('Exif');
    }

    expect($post->status)->toBe(BlogPostStatus::Draft)->and(count($post->coverFiles()))->toBe(3);
    $picker = Livewire::test(CreateBlogPost::class)->instance()->getSchema('form')->getComponent(fn ($component): bool => $component instanceof Builder);
    expect(array_map(fn ($block): string => $block->getName(), $picker->getBlockPickerBlocks()))->not->toContain('html');

    // The draft: 404 for visitors, a marked preview for the writer.
    v32Visitor($this);
    $this->get('/blog/'.$slug)->assertNotFound();
    $this->actingAs($writer)->get('/blog/'.$slug)->assertOk()->assertSee('Черновик — виден только сотрудникам')->assertSee('noindex,nofollow', false);

    // The manager schedules it for tomorrow 09:00.
    $manager = User::factory()->manager()->create();
    $this->actingAs($manager);
    Livewire::test(EditBlogPost::class, ['record' => $post->getRouteKey()])
        ->fillForm(['status' => 'published', 'published_at' => '2026-12-25 09:00:00'])
        ->call('save')->assertHasNoFormErrors();
    expect($post->refresh()->isScheduled())->toBeTrue()->and(v32Queued())->toBe([]);
    v32Visitor($this);
    $this->get('/blog/'.$slug)->assertNotFound();
    $this->get('/blog')->assertNotFound();
    $this->get('/blog/rss.xml')->assertNotFound();
    expect(v32Sitemap())->not->toContain($slug);

    Carbon::setTestNow('2026-12-25 09:05:00');
    Queue::fake();
    $this->artisan('shop:content')->assertSuccessful();
    Queue::assertPushed(GenerateSitemap::class);
    expect(v32Queued())->toBe(['/blog', '/blog/'.$slug, '/blog/rubric/'.$rubric->slug]);
    $this->artisan('shop:content')->assertSuccessful();
    expect(v32Queued())->toBe([]);
    @unlink(app(ContentRunner::class)->runPath());
    $this->get('/blog')->assertSee('Как выбрать кроссовки для бега');
    $this->get('/blog/rubric/'.$rubric->slug)->assertSee('Как выбрать кроссовки для бега');

    // The article page.
    $html = (string) $this->get('/blog/'.$slug)->assertOk()->getContent();
    $main = homeMain($this->get('/blog/'.$slug));
    expect($main)->toContain('[product 1]')->toContain('25 декабря 2026')->not->toContain('alert(1)</script>')->not->toContain('javascript:')
        ->toContain('Кроссовки беговые')->toContain(number_format(4990, 0, '', Money::THOUSANDS_SEPARATOR))->toContain(number_format(5990, 0, '', Money::THOUSANDS_SEPARATOR))->toContain('В корзину')
        ->not->toContain('Тайный товар')
        ->and($html)->toContain('<link rel="canonical" href="'.url('/blog/'.$slug).'">')
        ->toContain('<meta property="og:type" content="article">')
        ->toMatch('~<img[^>]+width="\d+"[^>]+height="\d+"[^>]+fetchpriority="high"|<img[^>]+fetchpriority="high"[^>]+width="\d+"~');
    $types = v32Types($html);
    expect($types)->toContain('BlogPosting')->toContain('BreadcrumbList')->not->toContain('Product')
        ->and(array_count_values($types)['FAQPage'])->toBe(1);

    $rss = $this->get('/blog/rss.xml')->assertOk();
    expect($rss->headers->getCookies())->toBe([])
        ->and((string) $rss->getContent())->toContain('<link>'.url('/blog/'.$slug).'</link>')->toContain('<enclosure')
        ->not->toContain(number_format(4990, 0, '', Money::THOUSANDS_SEPARATOR))->and(substr_count((string) $rss->getContent(), '<item>'))->toBe(1)
        ->and((string) $this->get('/llms.txt')->getContent())->toContain('## Статьи');

    // The guest buys from the article; the wholesale customer sees a price of their own; a new price shows at once.
    $this->post(route('cart.add'), ['product_id' => $sneakers->id])->assertRedirect();
    expect(CartItem::query()->where('product_id', $sneakers->id)->count())->toBe(1);
    v32Visitor($this);
    gpSignInAs($this, $wholesale);
    expect(homeMain($this->get('/blog/'.$slug)))->toContain(number_format(3000, 0, '', Money::THOUSANDS_SEPARATOR));
    v32Visitor($this);
    $sneakers->update(['base_price' => '4490.00']);
    expect(homeMain($this->get('/blog/'.$slug)))->toContain(number_format(4490, 0, '', Money::THOUSANDS_SEPARATOR));

    // A menu item, a new address, and unpublishing.
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    Livewire::test(CreateMenuItem::class)->fillForm(['label' => 'Наш блог', 'link_type' => 'blog'])->call('create')->assertHasNoFormErrors();
    $this->get('/')->assertSee('Наш блог');
    v32Queued();
    $post->refresh()->update(['slug' => 'krossovki-dlya-bega']);
    $this->get('/blog/'.$slug)->assertStatus(301)->assertRedirect('/blog/krossovki-dlya-bega');
    expect(v32Queued())->toEqualCanonicalizing(['/blog/krossovki-dlya-bega', '/blog/'.$slug]);

    connectTelegramBot(['miniapp_enabled' => true]);
    $account = TelegramAccount::factory()->create(['telegram_user_id' => 777]);
    $miniApp = tgSession($account) + [TelegramMode::START_KEY => 'b_'.$post->id];
    v32Visitor($this);
    $this->withSession($miniApp)->get('/tg/start')->assertRedirect(route('blog.show', 'krossovki-dlya-bega'));
    $this->flushSession();

    $this->actingAs($manager);
    Livewire::test(EditBlogPost::class, ['record' => $post->refresh()->getRouteKey()])
        ->fillForm(['status' => 'draft'])->call('save')->assertHasNoFormErrors();
    v32Visitor($this);
    $this->get('/blog/krossovki-dlya-bega')->assertNotFound();
    $this->get('/blog')->assertNotFound();
    $this->get('/blog/rss.xml')->assertNotFound();
    $this->get('/')->assertDontSee('Наш блог');
    $this->withSession($miniApp)->get('/tg/start')->assertRedirect(route('home'))->assertSessionHas(TelegramStartParamResolver::NOTICE_KEY);
    expect(AdminAuditEntry::query()->where('subject_type', 'blog_posts')->orderBy('id')->pluck('action')->map(fn ($a) => $a instanceof AuditAction ? $a->value : $a)->all())
        ->toContain(AuditAction::BlogPostPublished->value, AuditAction::BlogPostUnpublished->value);
});

it('runs scenario 40: a rule collection, a category banner and questions', function (): void {
    Cache::flush();
    Storage::fake('public');
    Storage::fake('local');
    Carbon::setTestNow('2026-12-24 12:00:00');
    attrMigrated();

    $shoes = Category::factory()->create(['name' => 'Обувь', 'slug' => 'obuv']);
    $sneakersCategory = Category::factory()->childOf($shoes)->create(['name' => 'Кроссовки', 'slug' => 'krossovki']);
    $accessories = Category::factory()->create(['name' => 'Аксессуары', 'slug' => 'aksessuary']);
    $season = facetAttr('sezon', attributes: ['index_single_value' => true]);
    $summer = facetValue($season, 'leto', 'Лето');
    facetSet($shoes, [$season]);
    setSettings(CatalogSettings::class, ['seo_single_value_min_products' => 1]);

    $belt = groupProduct($accessories, 'Ремень', ['base_price' => '900.00', 'brand' => 'Марка', 'stock_qty' => 5]);
    $sandals = groupProduct($sneakersCategory, 'Сандалии', ['base_price' => '2500.00', 'brand' => 'Марка', 'stock_qty' => 5]);
    $boots = groupProduct($shoes, 'Кеды', ['base_price' => '3200.00', 'brand' => 'Другая', 'stock_qty' => 5]);
    groupProduct($shoes, 'Без остатка', ['base_price' => '100.00', 'stock_qty' => 0]);
    groupProduct($shoes, 'Цена по запросу', ['base_price' => '0.00', 'price_on_request' => true, 'stock_qty' => 5]);
    DB::table('product_attribute_values')->insert(['product_id' => $sandals->id, 'attribute_id' => $season->id, 'attribute_value_id' => $summer->id]);
    $wholesale = CustomerGroup::factory()->create(['name' => 'Опт']);
    gpTier($boots, $wholesale, 1, '2900.00');
    app(GroupPriceRecalculator::class)->recalculate(Product::query()->pluck('id')->all());
    CatalogVersion::bump();
    $filterPage = '/catalog/obuv?a%5Bsezon%5D%5B0%5D=leto';

    // Before the settings change.
    $this->get('/collections')->assertNotFound();
    $categoryBefore = homeMain($this->get('/catalog/obuv'));

    colEnable();
    expect(homeMain($this->get('/catalog/obuv')))->toBe($categoryBefore);

    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $rules = ['name' => 'Подарки до 3 000 ₽', 'slug' => 'podarki-do-3000', 'mode' => 'rules', 'rule_categories' => [$accessories->id, $shoes->id], 'rule_price_to' => '3000', 'rule_in_stock' => true, 'is_active' => true];
    $preview = Livewire::test(CreateCollection::class)->fillForm($rules)->call('checkRules')->get('rulesPreview');
    expect($preview[0])->toBe('Товаров по правилам: 2')->and(Collection::query()->count())->toBe(0);
    // The wholesale price of the sneakers brings them in for that group only.
    expect(app(Collections::class)->preview(CollectionRules::fromForm($rules), app(CatalogAccess::class)->for($wholesale))['count'])->toBe(3);
    Livewire::test(CreateCollection::class)->fillForm(['name' => 'Пустая', 'mode' => 'rules'])->call('create')->assertHasFormErrors(['rule_categories']);
    Livewire::test(CreateCollection::class)->fillForm($rules)->call('create')->assertHasNoFormErrors();
    $gifts = Collection::query()->sole();
    v32Visitor($this);

    $names = ['Ремень', 'Сандалии', 'Кеды', 'Без остатка', 'Цена по запросу'];
    expect(colListed($gifts, $names))->toEqualCanonicalizing(['Ремень', 'Сандалии']);
    v32Visitor($this);
    gpSignInAs($this, $wholesale);
    expect(colListed($gifts, $names))->toContain('Кеды');
    v32Visitor($this);

    $filtered = (string) colPage($gifts, '?brand%5B0%5D=%D0%9C%D0%B0%D1%80%D0%BA%D0%B0&sort=price_asc')->assertOk()->getContent();
    expect(colRobots($filtered))->toBe('noindex,follow')->and(colCanonical($filtered))->toBe(url('/collections/podarki-do-3000'))
        ->and($filtered)->not->toContain('name="in_stock"');
    $plain = (string) colPage($gifts)->getContent();
    expect(colCanonical($plain))->toBe(url('/collections/podarki-do-3000'))->and(colRobots($plain))->toBeNull()
        ->and(json_encode(colJsonLd($plain, 'CollectionPage')))->toContain('ItemList')->not->toContain('price');

    $gifts->update(['filter_category_id' => $shoes->id]);
    expect((string) colPage($gifts)->getContent())->toContain('a[sezon]');

    // «Распродажа» needs the «Акции» section.
    $sale = colRules(['discounted' => true], ['name' => 'Распродажа', 'slug' => 'rasprodazha']);
    $belt->update(['compare_at_price' => '1200.00']);
    $noSales = CustomerGroup::factory()->create(['visible_sections' => array_values(array_diff(
        array_map(fn (StorefrontSection $section): string => $section->value, StorefrontSection::cases()),
        [StorefrontSection::Promotions->value],
    ))]);
    expect(colListed($sale, $names))->toBe(['Ремень']);
    v32Visitor($this);
    gpSignInAs($this, $noSales);
    colPage($sale)->assertNotFound();
    v32Visitor($this);

    // Duplicates (CL-20) and the sitemap.
    $allShoes = colRules(['categories' => [$shoes->id]], ['name' => 'Вся обувь', 'slug' => 'vsya-obuv']);
    $summerShoes = colRules(['categories' => [$shoes->id], 'attributes' => [['attribute_id' => $season->id, 'value_ids' => [$summer->id]]]], ['name' => 'Летняя обувь', 'slug' => 'letnyaya-obuv']);
    $empty = colRules(['brands' => ['Нет такой']], ['name' => 'Ничего', 'slug' => 'nichego']);
    $html = (string) colPage($allShoes)->getContent();
    expect([colRobots($html), colCanonical($html)])->toBe(['noindex,follow', url('/catalog/obuv')])
        ->and(colCanonical((string) $this->get($filterPage)->getContent()))->toBe(url('/collections/letnyaya-obuv'));
    $map = v32Sitemap();
    expect($map)->toContain('/collections/podarki-do-3000')->toContain('/collections/letnyaya-obuv')
        ->not->toContain('vsya-obuv')->not->toContain('nichego')->not->toContain('catalog/obuv?a%5Bsezon');
    colPage($empty)->assertOk()->assertSee('В подборке пока нет товаров');
    $this->get('/collections')->assertOk()->assertDontSee('/collections/nichego');

    $summerShoes->update(['is_active' => false]);
    expect(v32Sitemap())->toContain('catalog/obuv?a%5Bsezon')->not->toContain('letnyaya-obuv')
        ->and(colCanonical((string) $this->get($filterPage)->getContent()))->not->toContain('collections');

    // «Выбор редакции»: a manual list whose period ended yesterday and is then extended.
    setSettings(MarketingSettings::class, ['indexnow_enabled' => true, 'indexnow_key' => '0123456789abcdef0123456789abcdef']);
    $editors = colManual([$boots->id, $belt->id, $sandals->id], ['name' => 'Выбор редакции', 'slug' => 'vybor', 'ends_at' => now()->subDay()]);
    colPage($editors)->assertNotFound();
    v32Queued();
    $editors->update(['ends_at' => now()->addDay()]);
    $this->artisan('shop:content')->assertSuccessful();
    @unlink(app(ContentRunner::class)->runPath());
    expect(v32Queued())->toBe(['/collections/vybor']);
    $belt->update(['is_active' => false]);
    expect(colListed($editors->refresh(), $names))->toBe(['Кеды', 'Сандалии']);

    // A promo link and a menu item.
    $this->actingAs($admin);
    Livewire::test(CreatePromoLink::class)
        ->fillForm(['name' => 'Подарки', 'slug' => 'gifts', 'target_type' => PromoLinkTargetType::Collection->value, 'collection_id' => $gifts->id, 'utm_source' => 'vk'])
        ->call('create')->assertHasNoFormErrors();
    Livewire::test(CreateMenuItem::class)->fillForm(['label' => 'Подарки', 'link_type' => 'collection', 'collection_id' => $gifts->id])->call('create')->assertHasNoFormErrors();
    v32Visitor($this);
    expect($this->get('/go/gifts')->assertRedirect()->headers->get('Location'))->toContain('/collections/podarki-do-3000')->toContain('utm_source=vk');
    $this->get('/')->assertSee('href="/collections/podarki-do-3000"', false);

    // Home blocks of the collection.
    storeHomeBlocks([
        homeBlock('products', ['source' => 'collection', 'collection_id' => $gifts->id, 'limit' => 8, 'show_all' => true]),
        homeBlock('collections', ['mode' => 'selected', 'collection_ids' => [$gifts->id]]),
    ]);
    expect(homeMain($this->get('/')))->toContain('Сандалии')->toContain('/collections/podarki-do-3000')->not->toContain('Без остатка');

    // The manager builds the blocks of the category.
    $manager = User::factory()->manager()->create();
    $shoes->update(['blocks_bottom' => [homeBlock('html', ['html' => '<b>админский-блок</b>'])]]);
    $this->actingAs($manager);
    $banner = fn (string $link): array => [homeBlock('banner', ['title' => 'Баннер обуви', 'button_text' => 'Смотреть', 'button_link' => $link, 'image_upload' => [UploadedFile::fake()->image('b.jpg', 1600, 600)]])];
    Livewire::test(EditCategory::class, ['record' => $shoes->getRouteKey()])->fillForm(['blocks_top' => $banner('javascript:alert(1)')])->call('save')->assertHasErrors();
    $faq = homeBlock('faq', ['title' => 'Вопросы', 'json_ld' => true, 'items' => array_map(fn (int $i): array => ['question' => 'Вопрос '.$i.'?', 'answer' => '<p>Ответ.</p>'], [1, 2, 3])]);
    Livewire::test(EditCategory::class, ['record' => $shoes->getRouteKey()])
        ->fillForm(['blocks_top' => $banner('/collections/podarki-do-3000'), 'blocks_bottom' => [$faq]])->call('save')->assertHasNoFormErrors();
    expect(array_column($shoes->refresh()->blocks_bottom, 'type'))->toContain('html');
    v32Visitor($this);

    $category = (string) $this->get('/catalog/obuv')->assertOk()->getContent();
    expect($category)->toContain('Баннер обуви')->toContain('<details')
        ->and(array_count_values(v32Types($category))['FAQPage'])->toBe(1)
        ->and(substr_count($category, '"@type":"Question"'))->toBe(3);

    foreach (['/catalog/obuv?page=2', '/catalog/obuv?in_stock=1'] as $url) {
        expect((string) $this->get($url)->getContent())->not->toContain('Баннер обуви')->not->toContain('FAQPage');
    }

    // A text page: the text stays before the blocks.
    Page::factory()->create(['slug' => 'dostavka', 'content' => '<p>Текст доставки</p>', 'blocks' => [
        homeBlock('advantages', ['items' => [['icon' => 'truck', 'title' => 'Быстро', 'text' => 'в срок']]]), $faq,
    ]]);
    $page = homeMain($this->get('/page/dostavka'));
    expect(strpos($page, 'Текст доставки'))->toBeLessThan(strpos($page, 'Быстро'));

    // The Mini App opens the collection.
    connectTelegramBot(['miniapp_enabled' => true]);
    $account = TelegramAccount::factory()->create(['telegram_user_id' => 777]);
    $this->withSession(tgSession($account) + [TelegramMode::START_KEY => 'k_'.$gifts->id])->get('/tg/start')
        ->assertRedirect(route('collections.show', 'podarki-do-3000'));
    $this->flushSession();

    // Switched off, the promo link is stale and the menu item is gone.
    $gifts->update(['is_active' => false]);
    $this->followingRedirects()->get('/go/gifts')->assertSee('Ссылка устарела');
    $this->get('/')->assertDontSee('href="/collections/podarki-do-3000"', false);
});

it('runs scenario 41: history, receiving, a count and the digest', function (): void {
    Queue::fake([SendMailNotification::class, SendTelegramNotification::class]);
    sales(['stock_tracking' => true, 'low_stock_threshold' => 3]);
    $manager = User::factory()->manager()->create(['name' => 'Менеджер Тестов']);
    $admin = User::factory()->admin()->create();
    $mug = sellable(['name' => 'Кружка', 'sku' => 'MUG-1', 'stock_qty' => 40, 'cost_price' => '150.00']);
    $size = optionWith('Размер', ['M']);
    $shirt = variantCard(['name' => 'Футболка', 'sku' => 'SHIRT-1'], $size);
    $medium = variantOf($shirt, [$size->values[0]], ['sku' => 'SHIRT-M', 'stock_qty' => 5]);

    // Step 1: nothing of the section before the switches.
    $this->actingAs($admin)->get(StockReceiptResource::getUrl())->assertNotFound();
    expect(StockMovementResource::canAccess())->toBeFalse()->and(StockReceiptResource::canAccess())->toBeFalse();

    // Step 2: a checkout writes both movements in one statement, a refused one writes none.
    $cart = cartWith();
    CartItem::factory()->forProduct($mug)->create(['cart_id' => $cart->id, 'qty' => 2]);
    CartItem::factory()->forVariant($medium)->create(['cart_id' => $cart->id, 'qty' => 1]);
    DB::enableQueryLog();
    $order = app(OrderService::class)->createFromCart($cart, checkoutData());
    $inserts = preg_grep('/^insert into ["`]stock_movements["`]/', array_column(DB::getQueryLog(), 'query'));
    DB::disableQueryLog();
    expect($inserts)->toHaveCount(1)->and(StockMovement::query()->count())->toBe(2)
        ->and([$mug->refresh()->stock_qty, $medium->refresh()->stock_qty])->toBe([38, 4]);

    $tooMany = cartWith();
    CartItem::factory()->forProduct($mug)->create(['cart_id' => $tooMany->id, 'qty' => 50]);
    expect(fn () => app(OrderService::class)->createFromCart($tooMany, checkoutData()))->toThrow(Exception::class)
        ->and(StockMovement::query()->count())->toBe(2);

    // Step 3: a cancellation by the manager.
    app(OrderService::class)->changeStatus($order, OrderStatus::Cancelled, $manager);
    $cancel = StockMovement::query()->where('reason', StockMovementReason::OrderCancelled->value)->orderBy('id')->get();
    expect($cancel)->toHaveCount(2)->and($cancel->pluck('user_id')->unique()->all())->toBe([$manager->id]);

    // Step 5: the manual correction of the administrator.
    warehouse(['journal_enabled' => true, 'receiving_enabled' => true, 'receiving_cost_mode' => ReceivingCostMode::Average]);
    app(StockService::class)->adjust($mug->refresh(), -2);
    expect($mug->refresh()->stock_qty)->toBe(38)
        ->and(fn () => app(StockService::class)->adjust($mug, -100))->toThrow(StockOperationException::class);

    // Step 6: a receipt from a file by the manager, who cannot post it.
    PriceRule::factory()->create(['action' => PriceRuleAction::CostMarkupPercent, 'value' => '50', 'scope' => PriceRuleScope::All, 'is_active' => true]);
    $lines = app(ReceiptFileParser::class)->parse(ImportFiles::csv([
        ['Артикул', 'Количество', 'Цена закупки'], ['MUG-1', '20', '180'], ['SHIRT-M', '10', '600'], ['NOPE', '1', ''], ['SHIRT-1', '1', ''],
    ]));
    expect(array_filter(array_column($lines, 'error')))->toHaveCount(2);
    $receiving = app(ReceivingService::class);
    $receipt = $receiving->create([], array_values(array_filter($lines, fn (array $line): bool => $line['error'] === null)), $manager);
    expect($receipt->number)->toBe('ПР-000001')->and($mug->refresh()->stock_qty)->toBe(38)
        ->and(fn () => $receiving->post($receipt->id, $receipt->version, $manager))->toThrow(AuthorizationException::class);

    // Step 7: the administrator posts with the purchase prices (weighted average).
    $receipt = $receiving->saveHeader($receipt->id, ['update_costs' => true], $receipt->version, $admin);
    $receiving->post($receipt->id, $receipt->version, $admin);
    expect([$mug->refresh()->stock_qty, $medium->refresh()->stock_qty, $shirt->refresh()->stock_qty])->toBe([58, 15, 15])
        ->and($mug->cost_price)->toBe('160.34')
        ->and(PriceHistory::query()->where('source', PriceChangeSource::Receiving->value)->exists())->toBeTrue()
        ->and(fn () => $receiving->post($receipt->id, $receipt->version, $admin))->toThrow(Exception::class)
        ->and(app(WarehousePdfRenderer::class)->receipt($receipt->refresh()))->toStartWith('%PDF');

    // Step 8: the count takes the snapshot with the goods of unshipped orders.
    stocktaking();
    $held = variantOrder(OrderType::Order, $mug, null, 3);
    app(StockService::class)->deductForOrder($held->load('items'));
    $mug->refresh()->forceFill(['stock_qty' => 55])->save();
    $cup = sellable(['name' => 'Чашка', 'sku' => 'CUP-1', 'stock_qty' => 7]);
    $stocktake = startStocktake($admin);
    $line = stocktakeLine($stocktake, $mug);
    expect([$line?->book_qty, $line?->in_orders_qty])->toBe([55, 3]);
    $this->travel(1)->minutes();
    $later = variantOrder(OrderType::Order, $mug, null, 2);
    app(StockService::class)->deductForOrder($later->load('items'));
    expect($mug->refresh()->stock_qty)->toBe(53);
    count_($stocktake, $mug, 57, $manager);

    // Step 10: the posting takes the difference from the snapshot, not the figure counted.
    app(StocktakeService::class)->post($stocktake->refresh(), $admin);
    expect($mug->refresh()->stock_qty)->toBe(52)->and($cup->refresh()->stock_qty)->toBe(7)
        ->and(StockMovement::query()->where('reason', StockMovementReason::Stocktaking->value)->count())->toBe(1);

    // Step 11: the digest, once a day, not before the chosen hour.
    $settings = app(NotificationSettings::class);
    $settings->notify_emails = ['shop@example.com'];
    $settings->save();
    warehouse(['low_stock_enabled' => true, 'low_stock_digest_mail' => true, 'low_stock_hour' => 9, 'low_stock_digest_sent_on' => null]);
    $mug->refresh()->forceFill(['low_stock_threshold' => 60])->save();
    $this->travelTo(now()->addDay()->setTime(8, 12));
    Queue::fake([SendMailNotification::class]);
    Artisan::call('shop:low-stock');
    Queue::assertNothingPushed();
    $this->travelTo(now()->setTime(9, 12));
    Artisan::call('shop:low-stock');
    $this->travelTo(now()->setTime(10, 12));
    Artisan::call('shop:low-stock');
    Queue::assertPushed(SendMailNotification::class, 1);

    // Step 12: rows older than the term go.
    $first = StockMovement::query()->orderBy('id')->value('id');
    StockMovement::query()->whereKey($first)->update(['created_at' => now()->subMonths(24)->subDay()]);
    app(StockJournalPruner::class)->prune(microtime(true) + 30);
    expect(StockMovement::query()->whereKey($first)->exists())->toBeFalse()->and(StockMovement::query()->count())->toBeGreaterThan(3);
});

it('runs scenario 42: a return — goods, money and the report', function (): void {
    Queue::fake([SendOrderReturnMail::class, SendCustomerTelegramMessage::class]);
    Mail::fake();
    reportSettings(['reports_enabled' => true]);
    sales(['stock_tracking' => true]);
    $admin = User::factory()->admin()->create();
    $manager = User::factory()->manager()->create(['name' => 'Менеджер Тестов']);
    $anna = makeCustomer(['name' => 'Анна Петрова', 'email' => 'anna@example.com']);

    $size = optionWith('Размер', ['M']);
    $card = variantCard(['name' => 'Футболка'], $size);
    $shirt = variantOf($card, [$size->values[0]], ['stock_qty' => 4, 'base_price' => '1990.00']);
    $mug = sellable(['name' => 'Кружка', 'stock_qty' => 9]);
    $code = PromoCode::factory()->create(['code' => 'SPRING10', 'usage_count' => 1]);

    $this->travelTo(Carbon::parse('2027-03-01 12:00:00'));
    $order = soldOrder([], ['status' => OrderStatus::Confirmed]);
    OrderItem::factory()->forVariant($shirt, 3)->create(['order_id' => $order->id, 'variant_label' => 'Размер: M', 'price' => '1990.00', 'total' => '5970.00', 'promo_discount' => '597.00', 'cost_price' => '900.00', 'stock_applied_qty' => 3]);
    OrderItem::factory()->forProduct($mug, 1)->create(['order_id' => $order->id, 'price' => '450.00', 'total' => '450.00', 'promo_discount' => '45.00', 'cost_price' => '200.00', 'stock_applied_qty' => 1]);
    $order->forceFill(['items_total' => '6420.00', 'promo_discount' => '642.00', 'delivery_price' => '300.00', 'total' => '6078.00', 'promo_code_id' => $code->id, 'promo_code' => 'SPRING10', 'customer_id' => $anna->id, 'customer_name' => 'Анна Петрова', 'customer_email' => $anna->email])->save();
    PromoRedemption::query()->create(['promo_code_id' => $code->id, 'order_id' => $order->id, 'customer_hash' => 'x', 'discount_amount' => '642.00']);
    payments(['reports_enabled' => true]);
    pay($order->refresh(), 6078, $admin);
    app(SalesReportBuilder::class)->recalculate('2027-03-01');
    $firstDay = dayTotals('2027-03-01');

    // Before the settings: the routes of returns answer 404 and the recalculation of a day asks what it did before.
    $dayQueries = function (): int {
        app(SalesReportBuilder::class)->recalculate('2027-03-01');
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(SalesReportBuilder::class)->recalculate('2027-03-01');
        DB::disableQueryLog();
        expect(preg_grep('/order_return/', array_column(DB::getQueryLog(), 'query')))->toBe([]);

        return count(DB::getQueryLog());
    };
    $before = $dayQueries();
    $this->actingAs($admin)->get('/admin/order-returns')->assertNotFound();
    $this->get('/admin/order-returns/create?order='.$order->id)->assertNotFound();

    // Not yet completed: «Оформить возврат» is disabled.
    returnsOn();
    expect($dayQueries())->toBe($before);
    expect(app(ReturnService::class)->blockReason($order->refresh()->load('items')))->toBe(__('returns.blocked.status'));
    app(OrderService::class)->changeStatus($order, OrderStatus::Ready, $admin);
    app(OrderService::class)->changeStatus($order, OrderStatus::Completed, $admin);
    $history = $order->statusHistory()->count();

    // 10 March: the manager prepares, the administrator posts.
    $this->travelTo(Carbon::parse('2027-03-10 12:00:00'));
    $draft = draftReturn($order->refresh(), [0 => 1], [], $manager);
    expect($draft->number)->toBe('ВЗ-000001')->and($draft->goods_amount)->toBe('1791.00')->and($draft->refund_amount)->toBe('1791.00')
        ->and(fn () => draftReturn($order, [0 => 4], [], $manager))->toThrow(ReturnException::class)
        ->and(fn () => draftReturn($order, [0 => ['qty' => 1, 'amount' => '1700']], [], $manager))->toThrow(AuthorizationException::class)
        ->and(fn () => postReturn($draft, $manager))->toThrow(AuthorizationException::class)
        ->and($shirt->refresh()->stock_qty)->toBe(4)->and($order->refresh()->payment_status)->toBe(PaymentStatus::Paid);
    $statement = pdfText(app(WarehousePdfRenderer::class)->returnStatement($draft->load('order')));
    expect($statement)->toContain('Анна Петрова', 'Футболка', 'Одна тысяча семьсот девяносто один');

    $other = draftReturn($order, [0 => 3], [], $manager);
    postReturn($draft, $admin);
    expect($shirt->refresh()->stock_qty)->toBe(5)
        ->and(StockMovement::query()->where('source_number', 'ВЗ-000001')->value('reason'))->toBe(StockMovementReason::CustomerReturn)
        ->and($order->refresh()->status)->toBe(OrderStatus::Completed)->and($order->return_state)->toBe(ReturnState::Partial)
        ->and($order->statusHistory()->count())->toBe($history)->and($order->payment_status)->toBe(PaymentStatus::Paid)
        ->and(PaymentSummary::of($order)->overpaid())->toBe(179100)->and($code->refresh()->usage_count)->toBe(1)
        ->and(fn () => postReturn($other, $admin))->toThrow(ReturnException::class, 'доступно к возврату 2');

    $posted = OrderReturn::query()->whereKey($draft->id)->firstOrFail();
    $posted = app(ReturnService::class)->markRefunded($posted->id, $posted->version, new RefundMark, $admin);
    expect(OrderPayment::query()->where('kind', 'refund')->value('comment'))->toBe('Возврат ВЗ-000001')
        ->and(fn () => app(ReturnService::class)->cancel($posted->id, 'x', $posted->version, $admin))->toThrow(ReturnException::class);
    app(SalesReportBuilder::class)->recalculate('2027-03-01');
    app(SalesReportBuilder::class)->recalculate('2027-03-10');
    expect(dayTotals('2027-03-01')['revenue'])->toBe($firstDay['revenue'])
        ->and(dayTotals('2027-03-10')['returns'])->toBe(1)->and(dayTotals('2027-03-10')['return_qty'])->toBe(1)
        ->and(dayTotals('2027-03-10')['return_goods'])->toBe(179100);

    // 12 March: the broken mug is written off with the delivery price.
    $this->travelTo(Carbon::parse('2027-03-12 12:00:00'));
    $broken = returned($order->refresh(), [1 => 1], ['reason' => 'damaged', 'delivery_refund' => '300'], $admin);
    expect($broken->refund_amount)->toBe('705.00')->and($mug->refresh()->stock_qty)->toBe(9)
        ->and(StockMovement::query()->where('source_id', $broken->id)->where('source_type', 'return')->count())->toBe(0);
    app(SalesReportBuilder::class)->recalculate('2027-03-12');
    $written = dayTotals('2027-03-12');
    expect($written['return_costed'] - $written['return_cost'])->toBe(40500);

    // The last two shirts take the rest of the kopecks; the order is fully returned.
    $last = returned($order->refresh(), [0 => 2], [], $admin);
    expect($last->goods_amount)->toBe('3582.00')->and($order->refresh()->return_state)->toBe(ReturnState::Full)
        ->and($order->returned_amount)->toBe('6078.00')->and($code->refresh()->usage_count)->toBe(1);
    // With «Возвращать применение промокода» on, the full return gives the use back, once.
    Queue::assertNothingPushed();
    app(ReturnService::class)->cancel($last->id, 'Оформим заново', $last->version, $admin);
    returnsOn(['returns_release_promo' => true, 'returns_notify_customer' => true]);
    connectTelegramBot(['notify_order_returned' => true]);
    TelegramAccount::factory()->create(['customer_id' => $anna->id, 'chat_started_at' => now()]);
    // The same return is also the first one with the notice: one letter and one message.
    $last = postReturn(draftReturn($order->refresh(), [0 => 2], [], $admin), $admin, notify: true);
    expect($last->goods_amount)->toBe('3582.00')->and($code->refresh()->usage_count)->toBe(0)
        ->and(PromoRedemption::query()->where('order_id', $order->id)->sole()->released_at)->not->toBeNull();
    Queue::assertPushed(SendOrderReturnMail::class, 1);
    Queue::assertPushed(SendCustomerTelegramMessage::class, 1);

    app(ReturnService::class)->markRefunded($broken->id, $broken->version, new RefundMark, $admin);
    app(ReturnService::class)->markRefunded($last->id, $last->version, new RefundMark, $admin);
    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Refunded);

    // The buyer: no returns in the cabinet without the setting, then three of them without reasons; another buyer gets 404.
    signInCustomer($this, $anna);
    $this->get(route('customer.orders.show', $order->uuid))->assertOk()->assertDontSee('data-order-returns', false);
    nextRequest();
    warehouse(['returns_show_in_cabinet' => true]);
    signInCustomer($this, $anna);
    $this->get(route('customer.orders.show', $order->uuid))->assertOk()->assertSee(['ВЗ-000001', $broken->number, $last->number])->assertDontSee('Повреждён при доставке');
    nextRequest();
    signInCustomer($this, makeCustomer(['email' => 'else@example.com']));
    $this->get(route('customer.orders.show', $order->uuid))->assertNotFound();
    nextRequest();

    // The order cannot be deleted; anonymisation keeps the figures.
    expect(fn () => app(OrderService::class)->delete($order->refresh(), $admin))->toThrow(ReturnException::class);
    app(CustomerAnonymizer::class)->anonymize($anna);
    expect(OrderReturn::query()->where('status', StockDocumentStatus::Posted->value)->count())->toBe(3)
        ->and(pdfText(app(WarehousePdfRenderer::class)->returnStatement($last->fresh()->load('order'))))->not->toContain('Анна');

    warehouse(['returns_enabled' => false]);
    $this->actingAs($admin)->get('/admin/order-returns')->assertNotFound();
    expect($order->refresh()->return_state)->toBe(ReturnState::Full);
});
