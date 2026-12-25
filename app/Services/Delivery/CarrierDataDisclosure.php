<?php

declare(strict_types=1);

namespace App\Services\Delivery;

/**
 * NF-132: what leaves the shop, by operation. The summary of the shipment form and the draft for the privacy policy are
 * built from this list; a test compares it with the request the drivers get.
 */
final class CarrierDataDisclosure
{
    /** Fields of {@see Carriers\Data\ShipmentRequest} that carry data of the buyer or the parcel; the email only by a setting. */
    public const SHIPMENT = ['recipient_name', 'recipient_phone', 'city', 'address', 'postal', 'pickup_point', 'items', 'declared_value', 'cod', 'order_number', 'measures', 'comment'];

    public const QUOTE = ['city', 'postal', 'measures', 'declared_value'];

    public const TRACKING = ['tracking_number'];

    /** @return list<string> */
    public static function shipmentLabels(bool $email): array
    {
        return array_map(fn (string $field): string => __('shipments.disclosure.fields.'.$field), [...self::SHIPMENT, ...($email ? ['recipient_email'] : [])]);
    }

    /**
     * The draft block of the privacy policy; the lawyer of the owner checks the text.
     *
     * @param  list<string>  $carriers  names of the switched-on services
     */
    public static function policyDraft(array $carriers, bool $hints, bool $map, bool $email): string
    {
        $paragraphs = [__('shipments.disclosure.draft.title')];

        if ($carriers !== []) {
            $paragraphs[] = __('shipments.disclosure.draft.carriers', [
                'carriers' => implode(', ', $carriers),
                'quote' => mb_strtolower(implode(', ', array_map(fn (string $f): string => __('shipments.disclosure.fields.'.$f), self::QUOTE))),
                'shipment' => mb_strtolower(implode(', ', self::shipmentLabels($email))),
            ]);
        }

        if ($hints) {
            $paragraphs[] = __('shipments.disclosure.draft.hints');
        }

        if ($map) {
            $paragraphs[] = __('shipments.disclosure.draft.map');
        }

        $paragraphs[] = __('shipments.disclosure.draft.erasure');

        return implode("\n\n", $paragraphs);
    }
}
