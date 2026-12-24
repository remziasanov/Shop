<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\StripsMarkdownEscapes;
use App\Services\Warehouse\LowStockDigest;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * LS-06: the «low stock» digest to the staff.
 *
 * @phpstan-import-type Digest from LowStockDigest
 */
class LowStockDigestMail extends Mailable
{
    use StripsMarkdownEscapes;

    /**
     * @param  Digest  $digest
     */
    public function __construct(public readonly array $digest)
    {
        $this->stripMarkdownEscapesFromTextPart();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('warehouse.digest.subject', ['out' => $this->digest['out_count'], 'low' => $this->digest['low_count']]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.low-stock', with: [
            'digest' => $this->digest,
            'more' => $this->digest['out_count'] + $this->digest['low_count'] - count($this->digest['out']) - count($this->digest['low']),
        ]);
    }
}
