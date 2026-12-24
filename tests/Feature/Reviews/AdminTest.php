<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/reviews.php';
require_once __DIR__.'/../../Support/roles.php';

use App\Enums\ExportType;
use App\Enums\OrderStatus;
use App\Enums\ReviewStatus;
use App\Filament\Resources\Reviews\Pages\ListReviews;
use App\Filament\Resources\Reviews\Pages\ViewReview;
use App\Filament\Resources\Reviews\ReviewResource;
use App\Filament\Widgets\ReviewsPendingWidget;
use App\Models\Review;
use App\Models\User;
use App\Services\Export\ExportManager;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;

beforeEach(function (): void {
    reviewsOn();
    Mail::fake();
    $this->actingAs(User::factory()->admin()->create());
});

it('opens on the waiting reviews, oldest first, within 12 queries (RV-12, NF-92)', function (): void {
    $product = sellable();
    $old = Review::factory()->create(['product_id' => $product->id, 'created_at' => now()->subDays(2)]);
    $new = Review::factory()->create(['product_id' => $product->id]);
    $published = Review::factory()->published()->create();

    Livewire::test(ListReviews::class)
        ->assertSet('activeTab', 'pending')
        ->assertCanSeeTableRecords([$old, $new], inOrder: true)
        ->assertCanNotSeeTableRecords([$published])
        ->set('activeTab', 'all')
        ->assertCanSeeTableRecords([$published]);

    DB::enableQueryLog();
    Livewire::test(ListReviews::class);
    $queries = array_filter(DB::getQueryLog(), fn (array $q): bool => ! str_contains($q['query'], 'sessions'));
    expect(count($queries))->toBeLessThanOrEqual(12);
    DB::disableQueryLog();
});

it('filters by flags, photos, reply and a cancelled order (RV-12)', function (): void {
    $flagged = Review::factory()->create(['flags' => ['link']]);
    $replied = Review::factory()->create(['reply' => 'x']);
    $order = boughtOrder(sellable(), null);
    $cancelled = Review::factory()->create(['order_id' => $order->id]);
    $order->forceFill(['status' => OrderStatus::Cancelled])->save();

    Livewire::test(ListReviews::class)->set('activeTab', 'all')
        ->filterTable('with_flags')->assertCanSeeTableRecords([$flagged])->assertCanNotSeeTableRecords([$replied, $cancelled])
        ->resetTableFilters()->filterTable('without_reply')->assertCanNotSeeTableRecords([$replied])
        ->resetTableFilters()->filterTable('cancelled_after')->assertCanSeeTableRecords([$cancelled])->assertCanNotSeeTableRecords([$flagged])
        ->resetTableFilters()->searchTable($flagged->body)->assertCanSeeTableRecords([$flagged]);
});

it('offers the actions on the card and never an edit of rating or text (RV-13)', function (): void {
    $review = Review::factory()->create();

    Livewire::test(ViewReview::class, ['record' => $review->id])
        ->assertActionVisible('publish')->assertActionVisible('reject')->assertActionHidden('hide')
        ->callAction('publish')
        ->assertActionVisible('hide');

    expect($review->refresh()->status)->toBe(ReviewStatus::Published)
        ->and(ReviewResource::canCreate())->toBeFalse()
        ->and(ReviewResource::canEdit($review))->toBeFalse()
        ->and(array_keys(ReviewResource::getPages()))->toBe(['index', 'view']);
});

it('bulk-publishes and rejects with a reason (RV-13)', function (): void {
    $reviews = Review::factory()->count(3)->create();

    Livewire::test(ListReviews::class)->callTableBulkAction('bulk_reject', $reviews->take(2), ['reason' => 'Повтор']);
    Livewire::test(ListReviews::class)->callTableBulkAction('bulk_publish', $reviews->skip(2));

    expect(Review::query()->where('status', 'rejected')->count())->toBe(2)->and(Review::query()->where('status', 'published')->count())->toBe(1);
});

it('hides actions from a viewer (NF-90)', function (): void {
    $review = Review::factory()->create();
    $this->actingAs(staffWith(['dashboard.view', 'reviews.view']));

    Livewire::test(ViewReview::class, ['record' => $review->id])
        ->assertActionHidden('publish')->assertActionHidden('reply')->assertActionHidden('delete_review');
    Livewire::test(ListReviews::class)->assertActionHidden('export');

    $this->actingAs(staffWith(['dashboard.view']));
    expect(ReviewResource::canAccess())->toBeFalse()->and(ReviewsPendingWidget::canView())->toBeFalse();
});

it('shows the badge and the dashboard tile of waiting reviews (RV-12)', function (): void {
    Review::factory()->count(2)->create();

    expect(ReviewResource::getNavigationBadge())->toBe('2')->and(ReviewsPendingWidget::canView())->toBeTrue();
    Livewire::test(ReviewsPendingWidget::class)->assertSee('Отзывы на проверке')->assertSee('2');
});

it('exports by the filters without contacts, the order number only with orders.view (RV-30)', function (): void {
    Storage::fake('local');
    $product = sellable(['name' => 'Термос', 'sku' => 'SKU-1']);
    $order = boughtOrder($product, null, ['customer_email' => 'secret@example.com']);
    Review::factory()->published()->create(['product_id' => $product->id, 'order_id' => $order->id, 'author_name' => 'Анна П.', 'body' => 'Текст отзыва', 'rating' => 4])
        ->forceFill(['notify_email' => 'secret@example.com'])->save();
    Review::factory()->create();

    $read = function (User $user) {
        $export = app(ExportManager::class)->request(ExportType::Reviews, ['status' => 'published'], $user);
        $reader = new Reader;
        $reader->open(Storage::disk('local')->path((string) $export->file_path));
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }

        $reader->close();

        return $rows;
    };

    $rows = $read(auth()->user());
    $flat = json_encode($rows, JSON_UNESCAPED_UNICODE);
    expect($rows)->toHaveCount(2)->and($rows[0])->toContain('Номер заказа', 'Покупка подтверждена')
        ->and($flat)->toContain('Термос', 'SKU-1', 'Анна П.', 'Текст отзыва', $order->number)->not->toContain('secret@example.com');

    $rows = $read(staffWith(['reviews.view', 'reviews.export']));
    expect($rows[0])->not->toContain('Номер заказа');

    expect(fn () => app(ExportManager::class)->request(ExportType::Reviews, [], staffWith(['reviews.view'])))->toThrow(AuthorizationException::class);
});

it('adds the rating columns to the catalog export only while reviews are on (RV-30)', function (): void {
    Storage::fake('local');
    publishedReview(sellable(), 4);
    $headers = function (): array {
        $export = app(ExportManager::class)->request(ExportType::Catalog, [], auth()->user());
        $reader = new Reader;
        $reader->open(Storage::disk('local')->path((string) $export->file_path));

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $reader->close();

                return $row->toArray();
            }
        }

        return [];
    };

    expect($headers())->toContain('Рейтинг', 'Отзывов');
    reviewsOn(['enabled' => false]);
    expect($headers())->not->toContain('Рейтинг', 'Отзывов');
});
