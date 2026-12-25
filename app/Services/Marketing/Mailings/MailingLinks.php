<?php

declare(strict_types=1);

namespace App\Services\Marketing\Mailings;

use App\Enums\MarketingChannel;
use App\Models\Mailing;
use App\Models\Product;
use App\Models\PromoLink;
use App\Services\Marketing\SystemLinks;

/**
 * ML-18: every address of a mailing gets a system promo link `/go/m{id}-{n}` per channel, with the labels of the mailing.
 */
final class MailingLinks
{
    /** Different addresses in one mailing. */
    public const MAX = 30;

    public function __construct(
        private readonly MailingText $text,
        private readonly MailingUrls $urls,
        private readonly SystemLinks $systemLinks,
    ) {}

    /**
     * The destinations of one channel: links of its text, the button and the product pages.
     *
     * @return list<string>
     */
    public function destinations(Mailing $mailing, MarketingChannel $channel): array
    {
        $destinations = $this->text->links((string) ($channel === MarketingChannel::Email ? $mailing->body : $mailing->telegram_body));

        if (filled($mailing->button_url) && filled($mailing->button_text)) {
            $button = $this->urls->normalize((string) $mailing->button_url);
            $destinations = $button === null ? $destinations : [...$destinations, $button];
        }

        $ids = array_map('intval', $mailing->product_ids ?? []);

        if ($ids !== []) {
            foreach (Product::query()->whereKey($ids)->get(['id', 'slug']) as $product) {
                $destinations[] = MailingRenderer::productPath($product);
            }
        }

        $unique = [];

        foreach ($destinations as $destination) {
            $unique[MailingText::key($destination)] ??= $destination;
        }

        return array_values($unique);
    }

    /**
     * Creates the missing links; safe to repeat.
     */
    public function create(Mailing $mailing): void
    {
        $number = PromoLink::query()->where('mailing_id', $mailing->id)->count();

        foreach ($mailing->channels as $value) {
            $channel = MarketingChannel::from($value);
            $existing = $this->of($mailing, $channel);

            foreach ($this->destinations($mailing, $channel) as $destination) {
                if (isset($existing[MailingText::key($destination)])) {
                    continue;
                }

                $this->systemLinks->ensure('m'.$mailing->id.'-'.(++$number), __('mailings.link_name', ['code' => $mailing->code]), $destination, [
                    'utm_source' => $channel->value,
                    'utm_medium' => 'mailing',
                    'utm_campaign' => $mailing->code,
                ], $mailing->id);
            }
        }
    }

    /**
     * @return array<string, PromoLink> {@see MailingText::key()} of the destination => link
     */
    public function of(Mailing $mailing, MarketingChannel $channel): array
    {
        return PromoLink::query()->where('mailing_id', $mailing->id)->where('is_system', true)->where('utm_source', $channel->value)->get()
            ->keyBy(fn (PromoLink $link): string => MailingText::key((string) $link->target_url))
            ->all();
    }
}
