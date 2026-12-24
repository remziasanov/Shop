<?php

declare(strict_types=1);

namespace App\Services\Stock;

use App\Enums\StatusChangeSource;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementReason;
use App\Models\User;

/**
 * SJ-05: what the caller of a stock operation knows and the operation cannot: who did it and from where, «cancelled»
 * against «expired», the document. Every field is optional: {@see StockService} fills the reason and the document of
 * an order operation itself, and {@see StockJournal} takes the signed-in staff member (else `system`) when neither a
 * user nor a source is given.
 */
final readonly class StockContext
{
    /**
     * @param  array<int, string>  $variantLabels  known labels by variant id (snapshots of order or document lines),
     *                                             so the journal needs no query for them
     */
    public function __construct(
        public ?StockMovementReason $reason = null,
        public ?int $userId = null,
        public ?StatusChangeSource $actor = null,
        public ?StockDocumentType $documentType = null,
        public ?int $documentId = null,
        public ?string $documentNumber = null,
        public ?string $comment = null,
        public array $variantLabels = [],
    ) {}

    /**
     * An action of a staff member or of the system: the source defaults as in the status history.
     */
    public static function by(?User $user, ?StatusChangeSource $source = null): self
    {
        return new self(userId: $user?->id, actor: $source ?? ($user !== null ? StatusChangeSource::Admin : StatusChangeSource::System));
    }

    /**
     * A buyer on the storefront: no staff member is recorded (SJ-05).
     */
    public static function customer(): self
    {
        return new self(actor: StatusChangeSource::Customer);
    }

    public static function because(StockMovementReason $reason): self
    {
        return new self(reason: $reason);
    }

    public function withReason(StockMovementReason $reason): self
    {
        return $this->copy(['reason' => $reason]);
    }

    public function withDocument(StockDocumentType $type, int $id, ?string $number): self
    {
        return $this->copy(['documentType' => $type, 'documentId' => $id, 'documentNumber' => $number]);
    }

    public function withComment(?string $comment): self
    {
        return $this->copy(['comment' => $comment]);
    }

    /**
     * @param  array<int, string>  $labels  by variant id
     */
    public function withVariantLabels(array $labels): self
    {
        return $this->copy(['variantLabels' => $labels + $this->variantLabels]);
    }

    /**
     * Fills what the caller left out.
     */
    public function withDefaults(StockMovementReason $reason, ?StockDocumentType $type = null, ?int $id = null, ?string $number = null): self
    {
        return $this->copy([
            'reason' => $this->reason ?? $reason,
            'documentType' => $this->documentType ?? $type,
            'documentId' => $this->documentType === null ? $id : $this->documentId,
            'documentNumber' => $this->documentType === null ? $number : $this->documentNumber,
        ]);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function copy(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }
}
