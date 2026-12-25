<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MailTemplateKey;
use App\Services\Notifications\HtmlEscaper;
use App\Support\MarkdownEscaper;

/**
 * Puts the edited texts and the parts added by code (positions, promo code, buttons) into one {@see MarketingContent}.
 * Every value is escaped here or by the templates (NF-120).
 */
final class AdContentFactory
{
    public function __construct(private readonly AdTexts $texts) {}

    /**
     * @param  array<string, string>  $values  variables of the key
     * @param  list<array{name: string, url: string, image: string|null, price: string}>  $products
     * @param  array{code: string, discount: string, until: string}|null  $promo
     * @param  array<string, mixed>|null  $draft
     */
    public function make(
        MailTemplateKey $key,
        array $values,
        string $buttonText,
        string $buttonUrl,
        string $telegramButtonText,
        string $telegramUrl,
        array $products = [],
        ?array $promo = null,
        ?string $note = null,
        ?array $draft = null,
    ): MarketingContent {
        $values += $promo === null ? [] : ['promo_code' => $promo['code'], 'promo_discount' => $promo['discount'], 'promo_until' => $promo['until']];
        $texts = $this->texts->render($key, $values, $draft);
        $body = $texts['intro'];
        $telegram = [HtmlEscaper::e($texts['telegram'])];

        foreach ($products as $product) {
            $telegram[] = HtmlEscaper::e('• '.$product['name'].' — '.$product['price']);
        }

        if ($note !== null) {
            $telegram[] = HtmlEscaper::e($note);
        }

        if ($promo !== null) {
            $line = __('mail_templates.promo_line', $promo);
            $body .= "\n\n**".MarkdownEscaper::inline($line).'**';
            $telegram[] = '<b>'.HtmlEscaper::e($line).'</b>';
        }

        return new MarketingContent(
            subject: $texts['subject'],
            body: $body,
            telegramHtml: implode("\n", $telegram),
            buttonText: $buttonText,
            buttonUrl: $buttonUrl,
            telegramButtonText: $telegramButtonText,
            telegramUrl: $telegramUrl,
            products: $products,
            outro: $texts['outro'] !== '' ? $texts['outro'] : null,
            note: $note,
        );
    }
}
