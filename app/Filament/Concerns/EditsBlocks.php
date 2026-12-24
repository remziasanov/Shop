<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Enums\BlockPlace;
use App\Models\User;
use App\Services\Blocks\BlockSaver;
use Closure;
use Illuminate\Database\Eloquent\Model;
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
        $this->previousBlocks = $this->preparedBlocks = [];

        try {
            foreach ($this->blockFields() as $field => $place) {
                if (! array_key_exists($field, $data)) {
                    continue;
                }

                $this->previousBlocks[$field] = $record?->getAttribute($field);
                $data[$field] = $this->preparedBlocks[$field] = app(BlockSaver::class)->prepare($place, $this->blockUser(), $data[$field], $this->previousBlocks[$field], 'data.'.$field);
            }
        } catch (Throwable $e) {
            $this->discardBlocks();

            throw $e;
        }

        return $data;
    }

    /**
     * Saves the owner; when that fails or halts, the files just created for its blocks are deleted.
     *
     * @template T
     *
     * @param  Closure(): T  $save
     * @return T
     */
    protected function keepingBlockFiles(Closure $save): mixed
    {
        try {
            return $save();
        } catch (Throwable $e) {
            $this->discardBlocks();

            throw $e;
        }
    }

    protected function cleanBlocks(Model $record): void
    {
        foreach ($this->previousBlocks as $field => $previous) {
            app(BlockSaver::class)->deleteObsolete($previous, $record->getAttribute($field));
        }
    }

    private function discardBlocks(): void
    {
        foreach ($this->preparedBlocks as $field => $prepared) {
            app(BlockSaver::class)->discard($this->previousBlocks[$field] ?? null, $prepared);
        }

        $this->preparedBlocks = [];
    }

    private function blockUser(): User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : abort(403);
    }
}
