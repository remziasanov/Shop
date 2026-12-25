<?php

declare(strict_types=1);

namespace App\Services\Marketing;

/**
 * What a composer hands to the sender (ML-09). The composer escapes every value: `body` is Markdown without raw HTML
 * (values through MarkdownEscaper), `telegramHtml` is Telegram HTML (values through HtmlEscaper). Product rows are
 * escaped by the template. The footer, the refusal link and the advertising mark are added by the sender.
 */
final class MarketingContent
{
    /**
     * @param  list<array{name: string, url: string, image: string|null, price: string}>  $products
     */
    public function __construct(
        public readonly string $subject,
        public readonly string $body,
        public readonly string $telegramHtml,
        public readonly ?string $buttonText = null,
        public readonly ?string $buttonUrl = null,
        public readonly ?string $telegramButtonText = null,
        /** `{APP_URL}/tg?to=go_{slug}`: opened as a Mini App button. */
        public readonly ?string $telegramUrl = null,
        public readonly array $products = [],
        public readonly ?string $preheader = null,
        /** Markdown after the positions, escaped like `body`. */
        public readonly ?string $outro = null,
        /** A plain line under the positions, added by code. */
        public readonly ?string $note = null,
    ) {}
}
