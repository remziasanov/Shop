<?php

declare(strict_types=1);

namespace App\Filament\Resources\Exchange\ExchangeSources\Pages;

use App\Filament\Resources\Exchange\ExchangeSources\ExchangeSourceResource;
use App\Models\ExchangeSource;
use App\Models\User;
use App\Services\Integrations\Exchange\ExchangeSources;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditExchangeSource extends EditRecord
{
    protected static string $resource = ExchangeSourceResource::class;

    public function getTitle(): string
    {
        return __('integrations.exchange.edit_title');
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var ExchangeSource $record */
        $record = $this->getRecord();
        $options = $record->options ?? [];
        // The address and the header value are never put into the component state (NF-177).
        unset($data['url'], $data['auth_header_value'], $data['options']);

        return $data + [
            'mode' => $options['mode'] ?? 'prices_stock',
            'empty_cell_policy' => $options['empty_cell_policy'] ?? 'keep',
            'stock_minus_open' => (bool) ($options['stock_minus_open'] ?? false),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $record instanceof ExchangeSource, 403);

        return app(ExchangeSources::class)->update($actor, $record, $data);
    }

    protected function afterSave(): void
    {
        // Typed secrets do not stay in the form.
        unset($this->data['url'], $this->data['auth_header_value']);
    }

    protected function getHeaderActions(): array
    {
        return [
            ExchangeSourceResource::decisionAction(),
            ExchangeSourceResource::checkAction(),
            ExchangeSourceResource::sampleAction(),
            ExchangeSourceResource::pauseAction(),
            ExchangeSourceResource::resumeAction(),
            DeleteAction::make()
                ->modalHeading(__('integrations.exchange.delete_title'))
                ->modalDescription(__('help_actions.imports.source_delete'))
                ->disabled(fn (ExchangeSource $record): bool => app(ExchangeSources::class)->isImporting($record))
                ->tooltip(fn (ExchangeSource $record): ?string => app(ExchangeSources::class)->isImporting($record) ? __('integrations.exchange.errors.delete_running') : null)
                ->using(function (ExchangeSource $record, DeleteAction $action): bool {
                    $actor = auth()->user();
                    abort_unless($actor instanceof User, 403);

                    try {
                        app(ExchangeSources::class)->delete($actor, $record);
                    } catch (ValidationException $e) {
                        $action->failureNotificationTitle(collect($e->errors())->flatten()->first());

                        return false;
                    }

                    return true;
                }),
        ];
    }
}
