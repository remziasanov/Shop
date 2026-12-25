<?php

declare(strict_types=1);

namespace App\Filament\Resources\CustomerSegments\Support;

use App\Exceptions\SegmentException;
use App\Models\User;
use App\Services\Segments\SegmentConditions;
use App\Services\Segments\SegmentPreview;
use Filament\Notifications\Notification;
use Livewire\Attributes\Locked;

/**
 * «Посчитать» on the create and edit pages (SG-07). Rights are checked by SegmentPreview on every call; the result is
 * cached under the staff member, so the key of another one reads nothing.
 */
trait PreviewsSegment
{
    #[Locked]
    public ?string $previewKey = null;

    public function countMembers(): void
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        try {
            $conditions = SegmentConditions::fromArray(SegmentFormData::toStored((array) ($this->data['conditions'] ?? [])));
        } catch (SegmentException $e) {
            $this->previewKey = null;
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }

        $this->previewKey = app(SegmentPreview::class)->start($actor, $conditions);
    }

    /**
     * @return array{status: string, count?: int, sample?: list<array{name: string, email: string}>}|null
     */
    public function previewResult(): ?array
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $this->previewKey === null ? null : app(SegmentPreview::class)->result($actor, $this->previewKey);
    }
}
