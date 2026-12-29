<?php

declare(strict_types=1);

namespace App\Services\Integrations\Exchange;

use App\Enums\AuditAction;
use App\Enums\EmptyCellPolicy;
use App\Enums\ExchangeFormat;
use App\Enums\ExchangeMissingUnits;
use App\Enums\ExchangePauseReason;
use App\Enums\ExchangeSchedule;
use App\Enums\ExchangeSourceKind;
use App\Enums\ImportMode;
use App\Enums\ImportStatus;
use App\Exceptions\ExchangeFileException;
use App\Exceptions\ImportFileException;
use App\Exceptions\OutboundUrlException;
use App\Models\ExchangeSource;
use App\Models\Import;
use App\Models\User;
use App\Services\Import\ImportReader;
use App\Services\Import\ImportWizard;
use App\Services\Import\PriceListImportAccess;
use App\Services\Integrations\OutboundUrlGuard;
use App\Services\Users\AuditLogger;
use App\Services\Users\PermissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * IX-02: the only writer of exchange sources, their addresses and authorization headers. Every action needs
 * `exchange.manage` (RB-11: checked here, not in forms).
 */
final class ExchangeSources
{
    public const LIMIT = 5;

    public const HEADER_NAMES = ['Authorization', 'X-Api-Key', 'X-Auth-Token'];

    public const HEADER_VALUE_MAX = 2000;

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
        private readonly OutboundUrlGuard $guard,
        private readonly ExchangeRunner $runner,
        private readonly ImportReader $reader,
        private readonly ExchangePaths $paths,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, #[SensitiveParameter] array $data): ExchangeSource
    {
        $this->authorize($actor);

        if (ExchangeSource::query()->count() >= self::LIMIT) {
            $this->fail('name', __('integrations.exchange.errors.limit', ['limit' => self::LIMIT]));
        }

        $source = new ExchangeSource;
        $source->forceFill(['code' => 'src-'.Str::lower(Str::random(12))] + $this->validate($data, null))->save();

        if ($source->kind === ExchangeSourceKind::Folder) {
            $this->paths->ensure($this->paths->folder($source));
        }

        $this->record(AuditAction::ExchangeSourceCreated, $actor, $source);

        return $source;
    }

    /**
     * A blank address or header value keeps the saved one (they are never shown again).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, ExchangeSource $source, #[SensitiveParameter] array $data): ExchangeSource
    {
        $this->authorize($actor);
        $values = $this->validate($data, $source);

        // Another address, format or kind: the next look is not compared with the last file.
        $changed = isset($values['url']) || $values['format'] !== $source->format || $values['kind'] !== $source->kind;

        // CP-11: another file would feed the price list columns of the saved mapping, and «очищать» would delete their
        // rows on blank cells.
        $policyChanged = ($values['options']['empty_cell_policy'] ?? null) !== ($source->options['empty_cell_policy'] ?? EmptyCellPolicy::Keep->value);

        if (($changed || $policyChanged) && ($source->options[PriceListImportAccess::SOURCE_OPTION] ?? false) === true
            && ! $this->permissions->allows($actor, PriceListImportAccess::PERMISSION)) {
            $this->fail('url', __('b2b.price_lists.import.source_forbidden'));
        }

        $this->dropUnreadable($source, $values);
        $source->forceFill($values + ($changed ? ['last_etag' => null, 'last_sha256' => null, 'failures_in_row' => 0] : []))->save();

        if ($source->kind === ExchangeSourceKind::Folder) {
            $this->paths->ensure($this->paths->folder($source));
        }

        $this->record(AuditAction::ExchangeSourceUpdated, $actor, $source);

        return $source;
    }

    public function delete(User $actor, ExchangeSource $source): void
    {
        $this->authorize($actor);

        // Under the import slot: no import of the source is created while it goes away.
        $delete = fn () => DB::transaction(function () use ($actor, $source): void {
            // What waits for a decision is not applied without its source.
            Import::query()->where('exchange_source_id', $source->id)
                ->whereIn('status', [ImportStatus::AwaitingDecision->value, ImportStatus::Analyzing->value, ImportStatus::Analyzed->value])
                ->update(['status' => ImportStatus::Cancelled->value, 'finished_at' => now()]);

            // A started import would go on as a manual one once the foreign key is null.
            if ($this->isImporting($source)) {
                $this->fail('delete', __('integrations.exchange.errors.delete_running'));
            }

            // A stuck one does not hold the source, and must not go on after it.
            Import::query()->where('exchange_source_id', $source->id)
                ->whereIn('status', [ImportStatus::Queued->value, ImportStatus::Processing->value])
                ->update(['status' => ImportStatus::Cancelled->value, 'finished_at' => now()]);

            $this->record(AuditAction::ExchangeSourceDeleted, $actor, $source);
            $source->delete();
        });

        try {
            app(ExchangeImports::class)->exclusively($delete);
        } catch (LockTimeoutException) {
            $this->fail('delete', __('integrations.exchange.errors.busy'));
        }
    }

    /**
     * An import of the source was started, has not finished and is not stuck
     * ({@see Import::STUCK_AFTER_MINUTES}).
     */
    public function isImporting(ExchangeSource $source): bool
    {
        $since = now()->subMinutes(Import::STUCK_AFTER_MINUTES);

        return Import::query()->where('exchange_source_id', $source->id)
            ->whereIn('status', [ImportStatus::Queued->value, ImportStatus::Processing->value])
            ->where(fn ($query) => $query
                ->where('last_activity_at', '>=', $since)
                ->orWhere(fn ($inner) => $inner->whereNull('last_activity_at')->where('updated_at', '>=', $since)))
            ->exists();
    }

    public function pause(User $actor, ExchangeSource $source): void
    {
        $this->authorize($actor);
        $source->forceFill(['paused_at' => now(), 'pause_reason' => ExchangePauseReason::Manual])->save();
        $this->record(AuditAction::ExchangeSourceUpdated, $actor, $source);
    }

    public function resume(User $actor, ExchangeSource $source): void
    {
        $this->authorize($actor);
        $source->forceFill(['paused_at' => null, 'pause_reason' => null, 'failures_in_row' => 0])->save();
        $this->record(AuditAction::ExchangeSourceUpdated, $actor, $source);
    }

    /**
     * «Загрузить образец»: the current file of the source as an import that waits at the mapping step of the wizard. It
     * is never analyzed or started: {@see saveMapping()} takes the mapping and removes it.
     *
     * @throws ValidationException
     */
    public function sample(User $actor, ExchangeSource $source): Import
    {
        $this->authorize($actor);
        $this->authorizeImports($actor);
        $working = null;

        try {
            $file = $this->runner->sample($source);

            if ($file === null) {
                $this->fail('sample', __('integrations.exchange.errors.no_file'));
            }

            $working = $this->runner->prepare($source, $file);
            $sheet = $this->reader->guessProductSheet($this->reader->sheets($working['path']));
            $headers = $this->reader->headers($working['path'], $sheet);

            if ($headers === []) {
                throw new ExchangeFileException('empty');
            }

            $this->discardSamples($source);
            $mapped = app(ExchangeMapping::class)->apply($source, $headers);

            $import = Import::query()->create([
                'user_id' => $actor->id,
                'exchange_source_id' => $source->id,
                'status' => ImportStatus::Uploaded,
                'mode' => ImportMode::PricesStock,
                'original_name' => mb_substr($source->name, 0, 200).'.'.$working['extension'],
                'file_path' => 'pending',
                'sheet' => $sheet,
                // The saved mapping is offered again, a new column by MappingMemory.
                'mapping' => array_filter($mapped['mapping']) === [] ? null : $mapped['mapping'],
                'analysis' => array_filter($mapped['mapping']) === [] ? null : ['headers' => $headers],
                'chunk_size' => 200,
            ]);

            $target = 'imports/'.$import->id.'/'.Str::random(40).'.'.$working['extension'];
            Storage::disk('local')->makeDirectory('imports/'.$import->id);

            if (! @rename($working['path'], Storage::disk('local')->path($target))) {
                $import->delete();

                throw new ExchangeFileException('folder');
            }

            $import->forceFill(['file_path' => $target])->save();

            return $import;
        } catch (ExchangeFileException $e) {
            $this->fail('sample', __($e->key()));
        } catch (ImportFileException $e) {
            $this->fail('sample', $e->getMessage());
        } finally {
            if ($working !== null) {
                @unlink($working['path']);
            }
        }
    }

    /**
     * Keep the mapping made on the sample in its source and remove the sample.
     *
     * @param  array<int|string, mixed>  $mapping
     *
     * @throws ValidationException
     * @throws ImportFileException
     */
    public function saveMapping(User $actor, Import $sample, ?string $sheet, array $mapping): ExchangeSource
    {
        $this->authorize($actor);
        $source = $sample->exchangeSource;

        if ($source === null || $sample->user_id === null || $sample->status !== ImportStatus::Uploaded) {
            $this->fail('mapping', __('import_ui.notifications.wrong_state'));
        }

        $headers = $this->reader->headers(Storage::disk('local')->path($sample->file_path), $sheet);

        if ($headers === []) {
            throw new ImportFileException(__('import.errors.empty_file'));
        }

        $valid = app(ImportWizard::class)->validateMapping($mapping, $headers);
        $lists = PriceListImportAccess::hasListColumns($valid);

        // CP-11: an automatic import has no author, so the right is asked of whoever saves its mapping.
        if ($lists && ! $this->permissions->allows($actor, PriceListImportAccess::PERMISSION)) {
            // The key of the wizard step, so the message is shown there.
            throw ValidationException::withMessages(['mapping' => __('b2b.price_lists.import.source_forbidden')]);
        }

        $options = $source->options ?? [];
        $options['sheet'] = $sheet;
        unset($options[PriceListImportAccess::SOURCE_OPTION]);

        if ($lists) {
            $options[PriceListImportAccess::SOURCE_OPTION] = true;
        }

        $source->forceFill([
            'mapping' => $valid,
            'mapping_headers' => array_map(fn (?string $header): string => (string) $header, $headers),
            'options' => $options,
            'last_etag' => null,
            'last_sha256' => null,
        ])->save();

        $this->record(AuditAction::ExchangeSourceUpdated, $actor, $source);
        $sample->delete();

        return $source;
    }

    private function discardSamples(ExchangeSource $source): void
    {
        Import::query()->where('exchange_source_id', $source->id)->whereNotNull('user_id')
            ->where('status', ImportStatus::Uploaded->value)->get()->each->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> column values; `url` and `auth_header_value` only when they change
     */
    private function validate(#[SensitiveParameter] array $data, ?ExchangeSource $source): array
    {
        $name = trim((string) ($data['name'] ?? $source?->name));

        if ($name === '' || mb_strlen($name) > 255) {
            $this->fail('name', __('integrations.exchange.errors.name'));
        }

        $kind = $this->enum(ExchangeSourceKind::class, $data['kind'] ?? $source?->kind, 'kind');
        $format = $this->enum(ExchangeFormat::class, $data['format'] ?? $source?->format, 'format');
        $schedule = $this->enum(ExchangeSchedule::class, $data['schedule'] ?? $source->schedule ?? ExchangeSchedule::Hourly, 'schedule');
        $missing = $this->enum(ExchangeMissingUnits::class, $data['missing_units'] ?? $source->missing_units ?? ExchangeMissingUnits::Keep, 'missing_units');
        $dailyAt = $data['daily_at'] ?? $source?->daily_at;
        $dailyAt = $dailyAt === null || $dailyAt === '' ? null : (int) $dailyAt;

        if ($schedule === ExchangeSchedule::Daily && ($dailyAt === null || $dailyAt < 0 || $dailyAt > 23)) {
            $this->fail('daily_at', __('integrations.exchange.errors.daily_at'));
        }

        $options = $source->options ?? [];
        $mode = ImportMode::tryFrom((string) ($data['mode'] ?? $options['mode'] ?? '')) ?? ImportMode::PricesStock;

        // Full synchronization is not offered to an automatic run.
        if ($mode === ImportMode::FullSync) {
            $this->fail('mode', __('import_ui.mapping.full_sync_forbidden'));
        }

        $options = array_merge($options, [
            'mode' => $mode->value,
            'empty_cell_policy' => (EmptyCellPolicy::tryFrom((string) ($data['empty_cell_policy'] ?? $options['empty_cell_policy'] ?? '')) ?? EmptyCellPolicy::Keep)->value,
            'stock_minus_open' => (bool) ($data['stock_minus_open'] ?? $options['stock_minus_open'] ?? false),
        ]);

        $values = [
            'name' => $name,
            'kind' => $kind,
            'format' => $format,
            'schedule' => $schedule,
            'daily_at' => $schedule === ExchangeSchedule::Daily ? $dailyAt : null,
            'missing_units' => $missing,
            'is_active' => (bool) ($data['is_active'] ?? $source->is_active ?? true),
            'options' => $options,
        ];

        if ($kind === ExchangeSourceKind::Folder) {
            return $values + ['url' => null, 'url_host' => null, 'auth_header_name' => null, 'auth_header_value' => null];
        }

        $url = trim((string) ($data['url'] ?? ''));

        if ($url !== '') {
            try {
                // The host is stored as it is checked (lower case, punycode).
                $target = $this->guard->check($url);
            } catch (OutboundUrlException $e) {
                $this->fail('url', $e->problem->message());
            }

            $values['url'] = $target->url;
            $values['url_host'] = $target->host;
        } elseif ($source === null || $source->url_host === null) {
            $this->fail('url', __('integrations.exchange.errors.url_required'));
        }

        return $values + $this->header($data, $source, isset($values['url']) && $source !== null && $this->originOf($source) !== $this->origin($values['url']));
    }

    /**
     * NF-177: a value that cannot be decrypted must be replaced, and is forgotten before it is: saving compares the new
     * value with the old one, which would decrypt it.
     *
     * @param  array<string, mixed>  $values
     */
    private function dropUnreadable(ExchangeSource $source, #[SensitiveParameter] array $values): void
    {
        foreach (['url' => 'url_required', 'auth_header_value' => 'header_value_required'] as $column => $error) {
            try {
                $source->getAttribute($column);
            } catch (DecryptException) {
                if (! array_key_exists($column, $values)) {
                    $this->fail($column, __('integrations.exchange.errors.'.$error));
                }

                $source->setRawAttributes(array_merge($source->getAttributes(), [$column => null]), true);
            }
        }
    }

    /** The origin of the saved address; null when there is none or it cannot be read. */
    private function originOf(ExchangeSource $source): ?string
    {
        try {
            return $source->url === null ? null : $this->origin($source->url);
        } catch (DecryptException) {
            return null;
        }
    }

    /** Scheme, host and port (IX-03, D-414). */
    private function origin(#[SensitiveParameter] string $url): string
    {
        $parts = parse_url($url) ?: [];
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        return $scheme.'://'.strtolower((string) ($parts['host'] ?? '')).':'.($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function header(#[SensitiveParameter] array $data, ?ExchangeSource $source, bool $otherOrigin): array
    {
        $name = array_key_exists('auth_header_name', $data) ? (string) $data['auth_header_name'] : (string) $source?->auth_header_name;

        if ($name === '') {
            return ['auth_header_name' => null, 'auth_header_value' => null];
        }

        if (! in_array($name, self::HEADER_NAMES, true)) {
            $this->fail('auth_header_name', __('integrations.exchange.errors.header_name'));
        }

        $value = (string) ($data['auth_header_value'] ?? '');

        if ($value === '') {
            // A saved secret is not carried over to another server.
            if ($source === null || $source->auth_header_name !== $name || $otherOrigin || ! $this->readable($source)) {
                $this->fail('auth_header_value', __('integrations.exchange.errors.header_value_required'));
            }

            return ['auth_header_name' => $name];
        }

        if (strlen($value) > self::HEADER_VALUE_MAX || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value) === 1) {
            $this->fail('auth_header_value', __('integrations.exchange.errors.header_value'));
        }

        return ['auth_header_name' => $name, 'auth_header_value' => $value];
    }

    private function readable(ExchangeSource $source): bool
    {
        try {
            return $source->credentials()[1] !== null;
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * @template T of \BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T
     */
    private function enum(string $enum, mixed $value, string $field): \BackedEnum
    {
        if ($value instanceof $enum) {
            return $value;
        }

        return (is_string($value) ? $enum::tryFrom($value) : null) ?? $this->fail($field, __('integrations.errors.value'));
    }

    private function record(AuditAction $action, User $actor, ExchangeSource $source): void
    {
        // Never the address or the header.
        $this->audit->record($action, $actor, $source, ['name' => $source->name, 'kind' => $source->kind->value]);
    }

    private function authorize(User $actor): void
    {
        if (! $this->permissions->allows($actor, 'exchange.manage')) {
            throw new AuthorizationException;
        }
    }

    private function authorizeImports(User $actor): void
    {
        if (! $this->permissions->allows($actor, 'imports.run')) {
            throw new AuthorizationException;
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages(['data.'.$field => $message]);
    }
}
