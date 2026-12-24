<?php

declare(strict_types=1);

namespace App\Filament\Resources\Reviews\Pages;

use App\Filament\Resources\Reviews\Actions\ReviewActions;
use App\Filament\Resources\Reviews\ReviewResource;
use App\Models\Review;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * @property Review $record
 */
class ViewReview extends ViewRecord
{
    protected static string $resource = ReviewResource::class;

    protected function resolveRecord(int|string $key): Model
    {
        /** @var Review $review */
        $review = parent::resolveRecord($key);

        return $review->load(['moderatedBy:id,name', 'repliedBy:id,name', 'events.user:id,name', 'order' => fn ($query) => $query->withTrashed()]);
    }

    public function getTitle(): string
    {
        return __('reviews.admin.singular').' #'.$this->record->id;
    }

    protected function getHeaderActions(): array
    {
        return [
            ReviewActions::publish(),
            ReviewActions::reject(),
            ReviewActions::restore(),
            ReviewActions::hide(),
            ReviewActions::reply(),
            ReviewActions::reply(publish: true),
            ReviewActions::removeReply(),
            ReviewActions::deletePhoto(),
            ReviewActions::delete()->successRedirectUrl(ReviewResource::getUrl('index')),
            Action::make('on_site')
                ->label(__('reviews.admin.actions.on_site'))
                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                ->color('gray')
                ->visible(fn (): bool => $this->record->product->deleted_at === null)
                ->url(fn (): string => route('product.show', $this->record->product->slug).'#reviews', shouldOpenInNewTab: true),
        ];
    }

    /** The page shows the current state after an action. */
    protected function afterActionCalled(Action $action): void
    {
        if (Review::query()->whereKey($this->record->getKey())->exists()) {
            $this->record->refresh()->load(['moderatedBy:id,name', 'repliedBy:id,name', 'events.user:id,name', 'photos']);
        } else {
            $this->redirect(ReviewResource::getUrl('index'));
        }
    }
}
