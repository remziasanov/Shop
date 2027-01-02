<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Support;

use App\Filament\Support\MeasureFields;
use App\Jobs\SetProductMeasures;
use App\Models\Product;
use App\Models\User;
use App\Services\Delivery\MeasureWriter;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * «Задать вес и габариты» (WD-08): empty fields leave the values of the products as they are. The work goes to the queue
 * in batches of {@see MeasureWriter::CHUNK}.
 */
class SetMeasuresBulkAction extends BulkAction
{
    public static function getDefaultName(): ?string
    {
        return 'setMeasures';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('delivery.bulk.label'))
            ->icon(Heroicon::OutlinedScale)
            ->visible(fn (): bool => MeasureFields::visible() && Gate::allows('bulk', Product::class))
            ->modalDescription(__('help_actions.products.bulk_measures'))
            ->schema([MeasureFields::weight('weight_g'), ...MeasureFields::dimensions()])
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, array $data): void {
                $user = auth()->user();
                abort_unless($user instanceof User && MeasureFields::visible() && Gate::allows('bulk', Product::class), 403);

                $values = array_filter(array_intersect_key($data, array_flip(MeasureWriter::FIELDS)), fn (mixed $value): bool => is_int($value));

                if ($values === []) {
                    Notification::make()->warning()->title(__('delivery.bulk.nothing'))->send();

                    return;
                }

                foreach (array_chunk($records->modelKeys(), MeasureWriter::CHUNK) as $ids) {
                    SetProductMeasures::dispatch(array_map(intval(...), $ids), $values, $user->id);
                }

                Notification::make()->success()->title(__('delivery.bulk.queued', ['count' => $records->count()]))->send();
            });
    }
}
