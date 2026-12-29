<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Enums\ExchangeFormat;
use App\Enums\ExchangeMissingUnits;
use App\Enums\ExchangePauseReason;
use App\Enums\ExchangeRunState;
use App\Enums\ExchangeSourceKind;
use App\Enums\ImportMode;
use App\Enums\ImportStatus;
use App\Enums\MediaSource;
use App\Enums\PhotoMode;
use App\Exceptions\ExchangeFileException;
use App\Exceptions\ImportFileException;
use App\Jobs\AnalyzeImport;
use App\Jobs\FetchExchangeFile;
use App\Models\ExchangeSource;
use App\Models\Import;
use App\Services\Import\ImportOptions;
use App\Services\Import\ImportReader;
use App\Settings\IntegrationSettings;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * IX-06: one look at one source: bring the file, compare it with the last one, and hand a changed one to the import
 * pipeline as an import without an author.
 */
final class ExchangeRunner
{
    /** IX-09: consecutive failures after which a source is paused. */
    public const PAUSE_AFTER = 20;

    public function __construct(
        private readonly ExchangeFeatures $features,
        private readonly ExchangeImports $imports,
        private readonly RemoteFileFetcher $fetcher,
        private readonly ExchangeFolder $folder,
        private readonly ExchangeFileInspector $inspector,
        private readonly CommerceMlConverter $converter,
        private readonly ExchangeMapping $mapping,
        private readonly ImportReader $reader,
        private readonly ExchangePaths $paths,
        private readonly ExchangeJournal $journal,
        private readonly ExchangeNotifier $notifier,
    ) {}

    public function check(int $sourceId): void
    {
        if (! $this->features->importEnabled()) {
            return;
        }

        // Two runs of one source never overlap (NF-180).
        $lock = Cache::lock('exchange:source:'.$sourceId, 120);

        if (! $lock->get()) {
            return;
        }

        try {
            $source = ExchangeSource::query()->find($sourceId);

            // A manual import is running, or this source waits for a decision: try again at the next round.
            if ($source === null || ! $source->is_active || $source->paused_at !== null || empty($source->mapping)
                || $this->imports->sourceIsBusy($source) || Import::anyRunning()) {
                return;
            }

            $this->look($source);
        } finally {
            $lock->release();
        }
    }

    /**
     * The file of a source right now, for the sample of the mapping step: no comparison with the last one.
     *
     * @return ExchangeFile|null null: the folder has no file
     *
     * @throws ExchangeFileException
     */
    public function sample(ExchangeSource $source): ?ExchangeFile
    {
        if ($source->kind === ExchangeSourceKind::Folder) {
            $name = $this->folder->newest($source);

            return $name === null ? null : $this->folder->copy($source, $name);
        }

        [$url, $header, $value] = $this->address($source);

        return $this->fetcher->fetch($url, $header, $value);
    }

    /**
     * A file in the form the import pipeline reads (CommerceML becomes a CSV); the given file is consumed.
     *
     * @return array{path: string, extension: string}
     *
     * @throws ExchangeFileException
     */
    public function prepare(ExchangeSource $source, ExchangeFile $file): array
    {
        $this->inspector->assert($file->path, $source->format);

        if ($source->format !== ExchangeFormat::CommerceMl) {
            return ['path' => $file->path, 'extension' => $source->format->value];
        }

        $converted = $this->paths->temporary();

        try {
            $this->converter->convert($file->path, $converted);
        } catch (ExchangeFileException $e) {
            @unlink($converted);

            throw $e;
        }

        @unlink($file->path);

        return ['path' => $converted, 'extension' => 'csv'];
    }

    private function look(ExchangeSource $source): void
    {
        $started = now();
        $file = null;
        $working = null;

        try {
            if ($source->kind === ExchangeSourceKind::Folder) {
                $seen = $this->folder->observe($source);
                $source->forceFill(['last_checked_at' => $started])->save();

                if (! $seen['ready'] || $seen['name'] === null) {
                    // Look again in a minute; without a queue the next round of the schedule does.
                    if ($seen['observed'] && config('queue.default') !== 'sync') {
                        FetchExchangeFile::dispatch($source->id)->delay(now()->addSeconds(ExchangeFolder::STABLE_SECONDS + 10));
                    }

                    return;
                }

                $file = $this->folder->copy($source, $seen['name']);
            } else {
                $source->forceFill(['last_checked_at' => $started])->save();
                [$url, $header, $value] = $this->address($source);
                $options = $source->options ?? [];
                $file = $this->fetcher->fetch($url, $header, $value, $source->last_etag, $options['last_modified'] ?? null);

                if ($file === null) {
                    $this->unchanged($source, $started);

                    return;
                }
            }

            $hash = (string) hash_file('sha256', $file->path);

            if ($hash === $source->last_sha256) {
                $this->remember($source, $file, $hash, false);
                $this->unchanged($source, $started, $file->bytes);
                $this->processed($source, $file);

                return;
            }

            $working = $this->prepare($source, $file);
            $this->import($source, $file, $working, $hash, $started);
        } catch (ExchangeFileException $e) {
            $this->failed($source, $started, $e->key(), $file);
        } catch (ImportFileException) {
            $this->failed($source, $started, 'integrations.exchange.errors.unreadable', $file);
        } finally {
            foreach (array_filter([$file?->path, $working['path'] ?? null]) as $temporary) {
                @unlink($temporary);
            }
        }
    }

    /**
     * @param  array{path: string, extension: string}  $working
     *
     * @throws ImportFileException
     */
    private function import(ExchangeSource $source, ExchangeFile $file, array $working, string $hash, CarbonInterface $started): void
    {
        $options = $source->options ?? [];
        $sheets = $this->reader->sheets($working['path']);
        $sheet = in_array($options['sheet'] ?? null, $sheets, true) ? $options['sheet'] : $this->reader->guessProductSheet($sheets);
        $headers = $this->reader->headers($working['path'], $sheet);

        if ($headers === []) {
            throw new ImportFileException(__('import.errors.empty_file'));
        }

        $mapped = $this->mapping->apply($source, $headers);
        $mode = ImportMode::tryFrom((string) ($options['mode'] ?? '')) === ImportMode::CreateUpdate ? ImportMode::CreateUpdate : ImportMode::PricesStock;
        $importOptions = ImportOptions::fromArray(['photo_mode' => PhotoMode::Skip->value] + $options, $mode);

        $import = $this->imports->exclusively(function () use ($source, $file, $working, $headers, $mapped, $sheet, $mode, $importOptions, $options): ?Import {
            if (Import::anyRunning() || $this->imports->running() !== null) {
                return null;
            }

            $import = Import::query()->create([
                'exchange_source_id' => $source->id,
                'status' => ImportStatus::Analyzing,
                'mode' => $mode,
                'original_name' => mb_substr($source->name, 0, 200).'.'.$working['extension'],
                'file_path' => 'pending',
                'sheet' => $sheet,
                'media_source' => MediaSource::None,
                'mapping' => $mapped['mapping'],
                'chunk_size' => 200,
                'options' => $importOptions->toArray(),
                'analysis' => ['headers' => $headers, 'exchange' => [
                    'missing' => $mapped['missing'],
                    'zero_missing' => $source->missing_units === ExchangeMissingUnits::Zero,
                    'minus_open' => (bool) ($options['stock_minus_open'] ?? false),
                    'file_time' => $file->time->toIso8601String(),
                ]],
                'last_activity_at' => now(),
            ]);

            $target = 'imports/'.$import->id.'/'.Str::random(40).'.'.$working['extension'];
            $disk = Storage::disk('local');
            $disk->makeDirectory('imports/'.$import->id);

            if (! @rename($working['path'], $disk->path($target))) {
                $import->delete();

                throw new ExchangeFileException('folder');
            }

            $import->forceFill(['file_path' => $target])->save();

            return $import;
        });

        // Another import took the slot: nothing is remembered, the next round brings the file again.
        if ($import === null) {
            return;
        }

        $this->remember($source, $file, $hash, true);
        $this->journal->add($source, ExchangeRunState::Fetched, $started, null, $import, $file->bytes);
        $this->processed($source, $file);

        // Without the article column there is nothing to analyze.
        if (! $mapped['sku']) {
            $this->imports->halt($import, 'columns_changed', ['columns' => implode(', ', $mapped['missing'])]);

            return;
        }

        AnalyzeImport::dispatch($import->id);
    }

    /**
     * @return array{0: string, 1: string|null, 2: string|null}
     *
     * @throws ExchangeFileException
     */
    private function address(ExchangeSource $source): array
    {
        try {
            [$url, $value] = $source->credentials();
        } catch (DecryptException) {
            throw new ExchangeFileException('secret');
        }

        return [$url, $source->auth_header_name, $value];
    }

    private function unchanged(ExchangeSource $source, CarbonInterface $started, ?int $bytes = null): void
    {
        $source->forceFill(['failures_in_row' => 0])->save();
        $this->journal->add($source, ExchangeRunState::Unchanged, $started, null, null, $bytes);
    }

    private function remember(ExchangeSource $source, ExchangeFile $file, string $hash, bool $changed): void
    {
        $options = $source->options ?? [];
        $options['last_modified'] = $file->lastModified;

        $source->forceFill([
            'options' => $options,
            'last_etag' => $file->etag,
            'last_sha256' => $hash,
            'failures_in_row' => 0,
        ] + ($changed ? ['last_changed_at' => now()] : []))->save();
    }

    private function processed(ExchangeSource $source, ExchangeFile $file): void
    {
        if ($file->folderName !== null) {
            $this->folder->done($source, $file);
        }
    }

    private function failed(ExchangeSource $source, CarbonInterface $started, string $messageKey, ?ExchangeFile $file): void
    {
        $failures = $source->failures_in_row + 1;
        // NF-177: trying again cannot make the address readable, so it pauses at once.
        $unreadable = $messageKey === 'integrations.exchange.errors.secret';
        $pause = $unreadable || $failures >= self::PAUSE_AFTER;
        $reason = $unreadable ? ExchangePauseReason::Unreadable : ExchangePauseReason::Failures;

        $source->forceFill(['failures_in_row' => $failures] + ($pause ? ['paused_at' => now(), 'pause_reason' => $reason] : []))->save();
        $this->journal->add($source, ExchangeRunState::Failed, $started, $messageKey, null, $file?->bytes);

        if ($file !== null) {
            // A bad file of the folder is put aside, not tried again for ever.
            $this->processed($source, $file);
        }

        if ($unreadable) {
            $this->notifier->notify(ExchangeNotifier::UNREADABLE, $source->name, __($messageKey));
        } elseif ($pause) {
            $this->notifier->notify(ExchangeNotifier::PAUSED, $source->name, __($messageKey));
        } elseif ($failures === app(IntegrationSettings::class)->exchange_notify_after) {
            $this->notifier->notify(ExchangeNotifier::UNREACHABLE, $source->name, __($messageKey));
        }
    }
}
