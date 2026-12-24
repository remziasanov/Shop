<?php

declare(strict_types=1);

namespace App\Services\Blocks;

use App\Enums\BlockPlace;
use App\Exceptions\ImageProcessingException;
use App\Models\User;
use App\Services\Home\HomeHtmlBlocks;
use App\Services\Home\HomeImages;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns the blocks of an editor form into the value to store, for every place (PB-06, PB-07): uploads become image
 * files, «HTML» blocks are kept from storage for users without `html_block.edit`, the whitelist and the limits apply.
 * Call {@see deleteObsolete()} and {@see deleteUploads()} after the owner is saved, {@see discard()} when it is not. The home page uses the same steps in its own page.
 */
final class BlockSaver
{
    public const MAX_BLOCKS = 30;

    public const MAX_BYTES = 200 * 1024;

    public function __construct(
        private readonly HomeImages $images,
        private readonly HomeHtmlBlocks $html,
        private readonly BlockSchema $schema,
    ) {}

    /**
     * Stored blocks as the user may see them in the form.
     *
     * @param  array<int|string, mixed>|null  $stored
     * @return list<array<string, mixed>>
     */
    public function forForm(User $user, ?array $stored): array
    {
        return $this->html->visibleTo($user, $stored ?? []);
    }

    /**
     * @param  array<int|string, mixed>|null  $submitted
     * @param  array<int|string, mixed>|null  $previous  blocks currently stored in the same place
     * @return list<array<string, mixed>>|null null = no blocks
     *
     * @throws ValidationException on a limit or a broken image, under `$errorKey`
     */
    public function prepare(BlockPlace $place, User $user, ?array $submitted, ?array $previous, string $errorKey): ?array
    {
        $previous = array_values($previous ?? []);
        // Types the place does not allow are dropped before any upload of theirs is processed.
        $merged = array_values(array_filter(
            $this->html->prepareForSave($user, array_values($submitted ?? []), $previous),
            fn (array $block): bool => is_string($block['type'] ?? null) && $place->allows($block['type']),
        ));

        if ($place->isLimited() && count($merged) > self::MAX_BLOCKS) {
            throw ValidationException::withMessages([$errorKey => __('blocks.errors.too_many', ['max' => self::MAX_BLOCKS])]);
        }

        try {
            $processed = $this->images->apply($merged, $previous);
        } catch (ImageProcessingException $e) {
            throw ValidationException::withMessages([$errorKey => $e->getMessage()]);
        }

        $clean = $this->schema->clean($place, $processed);

        if ($place->isLimited() && strlen((string) json_encode($clean)) > self::MAX_BYTES) {
            // The files of this attempt are not referenced by anything.
            $this->images->deleteObsolete($processed, $previous);

            throw ValidationException::withMessages([$errorKey => __('blocks.errors.too_large', ['max' => intdiv(self::MAX_BYTES, 1024)])]);
        }

        return $clean === [] ? null : $clean;
    }

    /**
     * The owner was not saved: delete at once the files {@see prepare()} created for it. Not tied to a commit, because
     * the surrounding transaction is about to be rolled back.
     *
     * @param  array<int|string, mixed>|null  $previous  every block still stored (their files are kept)
     * @param  array<int|string, mixed>|null  $prepared  result of {@see prepare()}
     */
    public function discard(?array $previous, ?array $prepared): void
    {
        if ($prepared !== null) {
            $this->images->deleteObsolete(array_values($prepared), array_values($previous ?? []));
        }
    }

    /**
     * Delete the temporary uploads of a saved form, after the surrounding transaction commits.
     *
     * @param  array<int|string, mixed>|null  $submitted  blocks as given to {@see prepare()}
     */
    public function deleteUploads(?array $submitted): void
    {
        DB::afterCommit(fn () => $this->images->deleteUploads($submitted ?? []));
    }

    /**
     * Delete image files that are no longer referenced, after the surrounding transaction commits.
     *
     * @param  array<int|string, mixed>|null  $previous
     * @param  array<int|string, mixed>|null  $current  null = the owner is gone
     */
    public function deleteObsolete(?array $previous, ?array $current): void
    {
        if ($previous === null || $previous === []) {
            return;
        }

        DB::afterCommit(fn () => $this->images->deleteObsolete(array_values($previous), array_values($current ?? [])));
    }
}
