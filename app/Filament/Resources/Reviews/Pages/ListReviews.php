<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reviews\Pages;

use App\Enums\ExportType;
use App\Enums\ReviewStatus;
use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Exports\Pages\ListExports;
use App\Filament\Resources\Reviews\ReviewResource;
use App\Filament\Resources\Reviews\Tables\ReviewsTable;
use App\Models\Review;
use App\Models\User;
use App\Services\Export\ReviewsExporter;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ListReviews extends ListRecords
{
    use HasPageHelp;

    protected static string $resource = ReviewResource::class;

    public static function helpPageId(): string
    {
        return 'list_reviews';
    }

    /**
     * «На проверке» (the default, with the count), «Опубликованные», «Отклонённые», «Скрытые», «Все».
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $pending = ReviewResource::pendingCount();
        $tabs = [];

        foreach (ReviewStatus::cases() as $status) {
            $tab = Tab::make(__('reviews.admin.tabs.'.$status->value))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('reviews.status', $status->value));
            $tabs[$status->value] = $status === ReviewStatus::Pending && $pending > 0 ? $tab->badge($pending) : $tab;
        }

        $tabs['all'] = Tab::make(__('reviews.admin.tabs.all'));

        return $tabs;
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return ReviewStatus::Pending->value;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label(__('reviews.admin.actions.export'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (): bool => Gate::allows('export', Review::class))
                ->action(function (): void {
                    abort_unless(Gate::allows('export', Review::class), 403);
                    $params = $this->exportParams();

                    if (app(ReviewsExporter::class)->count($params) > ReviewsExporter::MAX_ROWS) {
                        Notification::make()->warning()->title(__('reviews.export.too_many', ['max' => ReviewsExporter::MAX_ROWS]))->send();

                        return;
                    }

                    $user = Auth::user();
                    ListExports::start($params, $user instanceof User ? $user : null, ExportType::Reviews);
                }),
        ];
    }

    /**
     * The current tab, filters and search as a serializable array (RV-30).
     *
     * @return array<string, mixed>
     */
    public function exportParams(): array
    {
        $filters = $this->tableFilters ?? [];
        $params = [
            'status' => $this->activeTab === 'all' || $this->activeTab === null ? ($filters['status']['value'] ?? null) : $this->activeTab,
            'rating' => $filters['rating']['value'] ?? null,
            'product_id' => $filters['product_id']['value'] ?? null,
            'category_id' => $filters['category_id']['value'] ?? null,
            'customer_id' => $filters['customer_id']['value'] ?? null,
            'from' => $filters['period']['from'] ?? null,
            'until' => $filters['period']['until'] ?? null,
            'search' => $this->tableSearch ?: null,
        ];

        foreach (ReviewsTable::TOGGLES as $flag) {
            $params[$flag] = (bool) ($filters[$flag]['isActive'] ?? false) ?: null;
        }

        return array_filter($params, fn (mixed $value): bool => filled($value));
    }
}
