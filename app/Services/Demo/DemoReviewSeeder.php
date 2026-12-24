<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\OrderStatus;
use App\Enums\ReviewAction;
use App\Enums\ReviewStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\Review;
use App\Models\ReviewEvent;
use App\Models\User;
use App\Services\Catalog\CatalogVersion;
use App\Services\Reviews\ReviewPurchases;
use App\Services\Reviews\ReviewRatings;
use App\Services\Reviews\ReviewScreening;
use App\Services\Reviews\ReviewText;
use App\Settings\ReviewSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Demo reviews of version 3.2 (NF-96): 40 reviews on 12 demo products in every status, some with a shop reply, flags of
 * the automatic check or the «bought» mark (from a completed demo request). No photos, no switch is touched and nothing
 * is sent: the rows are written directly, not through the services that notify. The rating columns are recounted by
 * {@see ReviewRatings}.
 *
 * The authors are made up («Демо-покупатель N») and every row is recognisable by the `demo:` author key. Idempotent by
 * that key; a review the owner has moderated or changed is left alone. `shop:demo --fresh` removes them with the
 * demo products.
 */
final class DemoReviewSeeder
{
    public const AUTHOR_KEY = 'demo:%02d';

    public const COUNT = 40;

    /**
     * Demo products that are reviewed (indexes in {@see DemoCatalogSeeder::PRODUCTS}). The first six are bought in a
     * completed demo request, so their first review carries the «bought» mark.
     */
    public const PRODUCTS = [5, 10, 13, 16, 37, 25, 1, 3, 4, 11, 40, 42];

    /**
     * Status of the review by its position in the run of ten.
     *
     * @var list<ReviewStatus>
     */
    private const STATUSES = [
        ReviewStatus::Published, ReviewStatus::Published, ReviewStatus::Published, ReviewStatus::Pending,
        ReviewStatus::Published, ReviewStatus::Published, ReviewStatus::Rejected, ReviewStatus::Published,
        ReviewStatus::Pending, ReviewStatus::Hidden,
    ];

    /**
     * [rating, text or null].
     *
     * @var list<array{0: int, 1: string|null}>
     */
    private const TEXTS = [
        [5, 'Всё отлично, пользуюсь каждый день. Упаковано аккуратно.'],
        [4, 'Хорошая вещь за свои деньги, но доставку пришлось ждать на день дольше.'],
        [5, 'Соответствует описанию и фото. Рекомендую.'],
        [3, 'В целом нормально, ожидал чуть лучше качество сборки.'],
        [5, null],
        [4, 'Покупкой доволен, цвет чуть темнее, чем на экране.'],
        [2, 'Через неделю появился люфт, буду обращаться в магазин.'],
        [5, 'Брали в подарок — понравилось.'],
        [1, 'Подробности по ссылке http://example.com/demo'],
        [4, 'ОЧЕНЬ ХОРОШАЯ ВЕЩЬ, БРАЛ ДВА РАЗА И ВСЕМ СОВЕТУЮ'],
        [5, 'Позвоните мне: +7 900 000-00-00, расскажу подробнее.'],
        [3, 'Неплохо, но инструкция слишком краткая.'],
        [4, null],
    ];

    private const REPLIES = [
        'Спасибо за отзыв! Рады, что всё подошло.',
        'Спасибо, что написали. Передали замечание поставщику.',
    ];

    public function __construct(
        private readonly ReviewRatings $ratings,
        private readonly ReviewPurchases $purchases,
        private readonly ReviewSettings $settings,
    ) {}

    public function run(): void
    {
        $products = Product::query()
            ->whereIn('sku', array_map(DemoCatalogSeeder::sku(...), self::PRODUCTS))
            ->get()
            ->keyBy('sku');

        if ($products->isEmpty()) {
            return;
        }

        $orders = $this->completedDemoOrders();
        $moderator = User::query()->where('is_active', true)->orderBy('id')->value('id');
        $changed = [];

        for ($i = 0; $i < self::COUNT; $i++) {
            $product = $products->get(DemoCatalogSeeder::sku(self::PRODUCTS[$i % count(self::PRODUCTS)]));
            $key = sprintf(self::AUTHOR_KEY, $i + 1);

            if ($product === null || Review::query()->where('author_key', $key)->where('product_id', $product->id)->exists()) {
                continue;
            }

            $this->write($i, $key, $product, $orders, $moderator === null ? null : (int) $moderator);
            $changed[$product->id] = true;
        }

        foreach (array_keys($changed) as $productId) {
            DB::transaction(function () use ($productId): void {
                $this->ratings->lock($productId);
                $this->ratings->refresh($productId);
            });
        }

        // RV-28: the made-up buyers are never reminded, whenever the owner switches the reminders on.
        Order::query()->whereKey(array_map(fn (Order $order): int => $order->id, $orders))
            ->whereNull('review_request_sent_at')->toBase()->update(['review_request_sent_at' => now()]);

        if ($changed !== []) {
            CatalogVersion::bump();
        }
    }

    /**
     * @param  list<Order>  $orders
     */
    private function write(int $i, string $key, Product $product, array $orders, ?int $moderator): void
    {
        [$rating, $text] = self::TEXTS[$i % count(self::TEXTS)];
        $text = ReviewText::clean($text);
        $status = self::STATUSES[$i % count(self::STATUSES)];
        $flags = ReviewScreening::flags($text, null, $this->settings->stop_words);
        $created = CarbonImmutable::now()->subDays(self::COUNT - $i)->setTime(11 + $i % 8, ($i * 7) % 60);
        $purchase = $i < 6 ? $this->purchase($orders, $product->id) : null;

        $review = new Review(['rating' => $rating, 'body' => $text]);
        $review->forceFill([
            'product_id' => $product->id,
            'order_id' => $purchase['order'] ?? null,
            'variant_id' => $purchase['variant'] ?? null,
            'variant_label' => $purchase['label'] ?? null,
            'author_key' => $key,
            'author_name' => 'Демо-покупатель '.($i + 1),
            'status' => $status,
            'flags' => $flags === [] ? null : $flags,
            'verified_purchase' => $purchase !== null,
            'consent_at' => $created,
            'created_at' => $created,
            'updated_at' => $created,
        ]);

        if ($status !== ReviewStatus::Pending) {
            $review->forceFill(['moderated_by_user_id' => $moderator, 'moderated_at' => $created->addHours(2)]);
        }

        if ($status === ReviewStatus::Published || $status === ReviewStatus::Hidden) {
            $review->forceFill(['published_at' => $created->addHours(2)]);
        }

        if ($status === ReviewStatus::Rejected || $status === ReviewStatus::Hidden) {
            $review->forceFill(['reject_reason' => $this->settings->reject_reasons[0] ?? null]);
        }

        if ($status === ReviewStatus::Published && $i % 5 === 0) {
            $review->forceFill(['reply' => self::REPLIES[intdiv($i, 5) % count(self::REPLIES)], 'replied_by_user_id' => $moderator, 'replied_at' => $created->addDay()]);
        }

        $review->save();

        $action = match ($status) {
            ReviewStatus::Published => ReviewAction::Published,
            ReviewStatus::Rejected => ReviewAction::Rejected,
            ReviewStatus::Hidden => ReviewAction::Hidden,
            ReviewStatus::Pending => null,
        };

        ReviewEvent::query()->create(['review_id' => $review->id, 'action' => ReviewAction::Created]);

        if ($action !== null) {
            ReviewEvent::query()->create(['review_id' => $review->id, 'user_id' => $moderator, 'action' => $action, 'reason' => $review->reject_reason]);
        }
    }

    /**
     * @return list<Order>
     */
    private function completedDemoOrders(): array
    {
        return array_values(Order::query()->where('customer_email', 'like', 'demo-order-%@example.com')
            ->where('status', OrderStatus::Completed->value)->orderBy('id')->get()->all());
    }

    /**
     * @param  list<Order>  $orders
     * @return array{order: int, variant: int|null, label: string|null}|null
     */
    private function purchase(array $orders, int $productId): ?array
    {
        foreach ($orders as $order) {
            $item = $this->purchases->ofOrder($order, $productId);

            if ($item !== null) {
                return ['order' => $order->id, 'variant' => $item->variant_id, 'label' => $item->variant_label];
            }
        }

        return null;
    }
}
