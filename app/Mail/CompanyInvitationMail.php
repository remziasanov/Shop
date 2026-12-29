<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\StripsMarkdownEscapes;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;

/**
 * CO-07: a fixed text: the shop, the company, the role and the link. Nothing typed by the sender beyond the company
 * name, which is shortened and cannot become a link.
 */
class CompanyInvitationMail extends Mailable
{
    use StripsMarkdownEscapes;

    public const NAME_LIMIT = 60;

    public function __construct(
        public readonly string $shopName,
        public readonly string $companyName,
        public readonly string $roleName,
        public readonly string $acceptUrl,
    ) {
        $this->stripMarkdownEscapesFromTextPart();
    }

    /**
     * Shortens the name and breaks «a.b», «://» and «@» with an invisible separator, so no mail program links them.
     */
    public static function defang(string $name): string
    {
        $name = Str::limit(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $name)), self::NAME_LIMIT - 1, '…');
        $joiner = "\u{2060}";

        return (string) preg_replace(
            ['/(?<=[^\s.])\.(?=[^\s.])/u', '/:\/\//u', '/@/u'],
            [$joiner.'.'.$joiner, ':'.$joiner.'//', $joiner.'@'.$joiner],
            $name,
        );
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('b2b.companies.mail.invite_subject', ['shop' => $this->shopName]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.company-invitation');
    }
}
