<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Enums\BlockPlace;
use App\Models\User;
use App\Services\Blocks\BlockSaver;
use Illuminate\Database\Eloquent\Model;

/**
 * Block fields of a create / edit page (PB-06). The page names its fields in {@see blockFields()} and calls
 * {@see fillBlocks()} before filling the form, {@see saveBlocks()} before saving and {@see cleanBlocks()} after it.
 * The work itself is done by {@see BlockSaver}.
 */
trait EditsBlocks
{
    /** @var array<string, array<int|string, mixed>|null> blocks stored before this save */
    private array $previousBlocks = [];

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
        foreach ($this->blockFields() as $field => $place) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            $this->previousBlocks[$field] = $record?->getAttribute($field);
            $data[$field] = app(BlockSaver::class)->prepare($place, $this->blockUser(), $data[$field], $this->previousBlocks[$field], 'data.'.$field);
        }

        return $data;
    }

    protected function cleanBlocks(Model $record): void
    {
        foreach ($this->previousBlocks as $field => $previous) {
            app(BlockSaver::class)->deleteObsolete($previous, $record->getAttribute($field));
        }
    }

    private function blockUser(): User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : abort(403);
    }
}
