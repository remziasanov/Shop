<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Enums\BlockPlace;
use App\Models\User;
use App\Services\Blocks\BlockSaver;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Block fields of a create / edit page (PB-06). The page names its fields in {@see blockFields()} and calls
 * {@see fillBlocks()} before filling the form, {@see saveBlocks()} before saving, wraps the saving in {@see keepingBlockFiles()} and calls {@see cleanBlocks()} after it.
 * The work itself is done by {@see BlockSaver}.
 */
trait EditsBlocks
{
    /** @var array<string, array<int|string, mixed>|null> blocks stored before this save */
    private array $previousBlocks = [];

    /** @var array<string, list<array<string, mixed>>|null> blocks prepared for this save */
    private array $preparedBlocks = [];

    /** @var array<string, array<int|string, mixed>|null> blocks as the form sent them, with their uploads */
    private array $submittedBlocks = [];

    /**
     * @return array<string, BlockPlace> model attribute => place
     */
    abstract protected function blockFields(): array;

    /**
     * Stored blocks as the user may see them (the raw «HTML» never reaches the browser without the right).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function fillBlocks(array $data): array
    {
        foreach (array_keys($this->blockFields()) as $field) {
            $data[$field] = app(BlockSaver::class)->forForm($this->blockUser(), $data[$field] ?? null);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function saveBlocks(array $data, ?Model $record = null): array
    {
        $this->previousBlocks = $this->preparedBlocks = $this->submittedBlocks = [];

        try {
            foreach ($this->blockFields() as $field => $place) {
                if (! array_key_exists($field, $data)) {
                    continue;
                }

                $this->previousBlocks[$field] = $record?->getAttribute($field);
                $this->submittedBlocks[$field] = $data[$field];
                $data[$field] = $this->preparedBlocks[$field] = app(BlockSaver::class)->prepare($place, $this->blockUser(), $data[$field], $this->previousBlocks[$field], 'data.'.$field);
            }
        } catch (Throwable $e) {
            $this->discardBlocks($record);

            throw $e;
        }

        return $data;
    }

    /**
     * Saves the owner in one transaction; when that fails or halts, the files just created for its blocks are deleted,
     * except those the stored row turns out to reference (something may fail after the commit) — then the files that row
     * replaced are deleted instead.
     *
     * @template T
     *
     * @param  Closure(): T  $save
     * @param  Model|null  $record  the owner being edited
     * @return T
     */
    protected function keepingBlockFiles(Closure $save, ?Model $record = null): mixed
    {
        $saved = null;

        try {
            return DB::transaction(function () use ($save, &$saved): mixed {
                return $saved = $save();
            });
        } catch (Throwable $e) {
            $this->discardBlocks($saved instanceof Model ? $saved : $record);

            throw $e;
        }
    }

    protected function cleanBlocks(Model $record): void
    {
        foreach ($this->previousBlocks as $field => $previous) {
            app(BlockSaver::class)->deleteObsolete($previous, $record->getAttribute($field));
        }

        // Only now: until the owner is saved a retry needs the uploads.
        foreach ($this->submittedBlocks as $submitted) {
            app(BlockSaver::class)->deleteUploads($submitted);
        }
    }

    private function discardBlocks(?Model $owner): void
    {
        $stored = $owner?->getKey() !== null ? $owner->newQuery()->find($owner->getKey()) : null;

        foreach ($this->preparedBlocks as $field => $prepared) {
            $kept = array_merge($this->previousBlocks[$field] ?? [], $stored?->getAttribute($field) ?? []);
            app(BlockSaver::class)->discard($kept, $prepared);

            // The failure came after the row was stored: what it replaced has no owner any more.
            if ($stored !== null) {
                app(BlockSaver::class)->deleteObsolete($this->previousBlocks[$field] ?? null, $stored->getAttribute($field));
            }
        }

        $this->preparedBlocks = [];
    }

    private function blockUser(): User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : abort(403);
    }
}
