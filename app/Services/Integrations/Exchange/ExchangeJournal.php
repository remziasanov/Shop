<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Enums\ExchangeDirection;
use App\Enums\ExchangeRunState;
use App\Enums\ImportStatus;
use App\Models\ExchangeRun;
use App\Models\ExchangeSource;
use App\Models\Export;
use App\Models\Import;
use Carbon\CarbonInterface;

/**
 * IX-10: the rows of `exchange_runs`. A message is always a translation key.
 */
final class ExchangeJournal
{
    public function add(
        ExchangeSource $source,
        ExchangeRunState $state,
        CarbonInterface $startedAt,
        ?string $messageKey = null,
        ?Import $import = null,
        ?int $bytes = null,
    ): ExchangeRun {
        return ExchangeRun::query()->create([
            'exchange_source_id' => $source->id,
            'direction' => ExchangeDirection::In,
            'state' => $state,
            'import_id' => $import?->id,
            'bytes' => $bytes,
            'message_key' => $messageKey,
            'started_at' => $startedAt,
            // A fetched file is finished when its import is.
            'finished_at' => $state === ExchangeRunState::Fetched ? null : now(),
        ]);
    }

    /**
     * An order export (IX-10): no source; `rows` is the number of orders.
     */
    public function outbound(
        ExchangeRunState $state,
        CarbonInterface $startedAt,
        string $messageKey,
        ?Export $export = null,
        ?int $bytes = null,
        ?int $orders = null,
    ): ExchangeRun {
        return ExchangeRun::query()->create([
            'exchange_source_id' => null,
            'direction' => ExchangeDirection::Out,
            'state' => $state,
            'export_id' => $export?->id,
            'bytes' => $bytes,
            'rows' => $orders,
            'message_key' => $messageKey,
            'started_at' => $startedAt,
            'finished_at' => now(),
        ]);
    }

    public function update(Import $import, ExchangeRunState $state, ?string $messageKey = null): void
    {
        ExchangeRun::query()->where('import_id', $import->id)->update([
            'state' => $state->value,
            'message_key' => $messageKey,
            'rows' => $import->rows_total,
            'finished_at' => $state === ExchangeRunState::Fetched ? null : now(),
        ]);
    }

    /**
     * An automatic import reached a final state.
     */
    public function finished(Import $import): void
    {
        $failed = $import->status === ImportStatus::Failed;

        $this->update(
            $import,
            $failed ? ExchangeRunState::Failed : ExchangeRunState::Done,
            $failed ? 'integrations.exchange.errors.import_failed' : null,
        );
    }
}
