<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Enums\MarketingChannel;
use App\Enums\MarketingMessageKind;
use App\Enums\PromoLinkTargetType;
use App\Models\PromoLink;
use App\Services\Marketing\Mailings\MailingUrls;
use App\Services\Promo\PromoLinkResolver;
use InvalidArgumentException;

/**
 * ML-10: the `/go/…` links of advertising messages. They are marked `is_system`: hidden in the list by default and not
 * editable. Clicks are counted by the existing daily counters, without tying them to a person.
 */
final class SystemLinks
{
    /** The link of the cart reminder or of one chain on one channel. */
    public function forKind(MarketingMessageKind $kind, MarketingChannel $channel, string $path): PromoLink
    {
        if ($kind === MarketingMessageKind::Mailing) {
            throw new InvalidArgumentException('Mailing links are created per mailing.');
        }

        $medium = $kind === MarketingMessageKind::AbandonedCart ? 'reminder' : 'chain';

        return $this->ensure('m-'.str_replace('_', '-', $kind->value).'-'.$channel->value, $kind->label(), $path, [
            'utm_source' => $channel->value,
            'utm_medium' => $medium,
            'utm_campaign' => $kind->value,
        ]);
    }

    /**
     * @param  array{utm_source?: string, utm_medium?: string, utm_campaign?: string}  $utm
     */
    public function ensure(string $slug, string $name, string $path, array $utm, ?int $mailingId = null): PromoLink
    {
        // ML-18: only a mailing link may lead to an allowed external host.
        if (! PromoLinkResolver::isInternalPath($path) && ($mailingId === null || ! app(MailingUrls::class)->isAllowedExternal($path))) {
            throw new InvalidArgumentException('A system link leads to a page of the shop.');
        }

        $link = PromoLink::query()->where('slug', $slug)->first();

        // A link made by hand may hold the address: ours moves aside.
        if ($link !== null && ! $link->is_system) {
            $slug .= '-s';
            $link = PromoLink::query()->where('slug', $slug)->first();
        }

        $link ??= new PromoLink;
        $link->fill([
            'slug' => $slug,
            'name' => mb_substr($name, 0, 255),
            'target_type' => PromoLinkTargetType::Url,
            'target_url' => $path,
            'is_active' => true,
        ] + $utm);
        $link->forceFill(['is_system' => true, 'mailing_id' => $mailingId]);
        $link->save();

        return $link;
    }

    public function url(PromoLink $link): string
    {
        return rtrim((string) config('app.url'), '/').'/go/'.$link->slug;
    }

    /** The Mini App button: the existing launch parameter `go_{slug}`. */
    public function telegramUrl(PromoLink $link): string
    {
        return rtrim((string) config('app.url'), '/').'/tg?to=go_'.$link->slug;
    }
}
