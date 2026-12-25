<?php

declare(strict_types=1);

namespace App\Services\Marketing\Mailings;

use App\Enums\MailingPromoMode;
use App\Enums\MarketingChannel;
use App\Models\Customer;
use App\Models\Mailing;
use App\Models\Product;
use App\Models\PromoLink;
use App\Services\Marketing\AvailablePositions;
use App\Services\Marketing\MarketingContent;
use App\Services\Marketing\SystemLinks;
use App\Services\Notifications\HtmlEscaper;
use App\Support\ShopName;

/**
 * Builds one message of a mailing for one customer and channel (ML-09, ML-15): the texts with the values, the product
 * block with the prices of the customer's group, the button. With no system links (test, preview) every link leads
 * straight to its destination and clicks are not counted.
 */
final class MailingRenderer
{
    public function __construct(
        private readonly MailingText $text,
        private readonly MailingUrls $urls,
        private readonly AvailablePositions $positions,
        private readonly SystemLinks $systemLinks,
    ) {}

    /**
     * @param  array{code: string, discount: string, until: string}|null  $promo
     * @param  array<string, PromoLink>  $links  {@see MailingText::key()} of a destination => its system link
     */
    public function content(Mailing $mailing, Customer $customer, MarketingChannel $channel, ?array $promo, array $links = [], string $subjectPrefix = ''): MarketingContent
    {
        $values = [
            'name' => (string) $customer->name,
            'shop_name' => ShopName::get(),
            'promo_code' => $promo['code'] ?? '',
            'promo_until' => $promo['until'] ?? '',
            'promo_value' => $promo['discount'] ?? '',
        ];
        $replacements = array_map(fn (PromoLink $link): string => $this->systemLinks->url($link), $links);
        $products = $this->products($mailing, $customer, $replacements);
        $button = $this->button($mailing, $links);
        $line = $this->promoLine($mailing, $channel, $promo);

        if ($channel === MarketingChannel::Telegram) {
            $telegram = [$this->text->telegramHtml((string) $mailing->telegram_body, $values, $replacements)];

            foreach ($products as $product) {
                $telegram[] = '• <a href="'.HtmlEscaper::e($product['url']).'">'.HtmlEscaper::e($product['name']).'</a> — '.HtmlEscaper::e($product['price']);
            }

            if ($line !== null) {
                $telegram[] = '<b>'.HtmlEscaper::e($line).'</b>';
            }

            return new MarketingContent(
                subject: '',
                body: '',
                telegramHtml: implode("\n", $telegram),
                telegramButtonText: $button['text'] ?? null,
                telegramUrl: $button['telegram'] ?? null,
                products: $products,
                telegramExternal: $button['external'] ?? false,
            );
        }

        $html = $this->text->emailHtml((string) $mailing->body, $values, $replacements);

        if ($line !== null) {
            $html .= "\n<p><strong>".HtmlEscaper::e($line).'</strong></p>';
        }

        return new MarketingContent(
            subject: trim($subjectPrefix.' '.$this->text->subject((string) $mailing->subject, $values)),
            body: '',
            telegramHtml: '',
            buttonText: $button['text'] ?? null,
            buttonUrl: $button['url'] ?? null,
            products: $products,
            preheader: filled($mailing->preheader) ? $this->text->subject((string) $mailing->preheader, $values) : null,
            bodyHtml: $html,
            bodyText: $this->text->plain($html),
        );
    }

    /**
     * ML-19: a code the text does not mention is added under it, so that it reaches the reader.
     *
     * @param  array{code: string, discount: string, until: string}|null  $promo
     */
    private function promoLine(Mailing $mailing, MarketingChannel $channel, ?array $promo): ?string
    {
        $source = (string) ($channel === MarketingChannel::Email ? $mailing->body : $mailing->telegram_body);

        if ($promo === null || $mailing->promo_mode === MailingPromoMode::None || str_contains($source, '{promo_code}')) {
            return null;
        }

        return __('mail_templates.promo_line', $promo);
    }

    /**
     * @param  array<string, string>  $replacements
     * @return list<array{name: string, url: string, image: string|null, price: string}>
     */
    private function products(Mailing $mailing, Customer $customer, array $replacements): array
    {
        $rows = [];

        foreach ($this->positions->ofProducts(array_map('intval', $mailing->product_ids ?? []), $customer) as $position) {
            $product = $position['product'];
            $destination = self::productPath($product);
            $image = $product->mainImage;
            $rows[] = [
                'name' => (string) $product->name,
                'url' => $replacements[MailingText::key($destination)] ?? $this->urls->absolute($destination),
                'image' => $image === null ? null : url($image->urlSmall()),
                'price' => $position['price'],
            ];
        }

        return $rows;
    }

    public static function productPath(Product $product): string
    {
        return '/product/'.rawurlencode((string) $product->slug);
    }

    /**
     * @param  array<string, PromoLink>  $links
     * @return array{text: string, url: string, telegram: string, external: bool}|null
     */
    private function button(Mailing $mailing, array $links): ?array
    {
        $destination = filled($mailing->button_url) ? $this->urls->normalize((string) $mailing->button_url) : null;

        if ($destination === null || blank($mailing->button_text)) {
            return null;
        }

        $link = $links[MailingText::key($destination)] ?? null;
        $external = ! str_starts_with($destination, '/');
        $url = $link === null ? $this->urls->absolute($destination) : $this->systemLinks->url($link);

        return [
            'text' => (string) $mailing->button_text,
            'url' => $url,
            'telegram' => $link === null || $external ? $url : $this->systemLinks->telegramUrl($link),
            'external' => $external,
        ];
    }
}
