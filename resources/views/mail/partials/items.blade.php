@php($money = fn (?string $value): string => $value === null ? __('notifications.mail.price_on_request') : \App\Support\Money::format(\App\Support\Money::fromRubles($value)))
<x-mail::table>
| {{ __('notifications.mail.item_name') }} | {{ __('notifications.mail.item_qty') }} | {{ __('notifications.mail.item_total') }} |
| :-- | :-: | --: |
@foreach ($order->items as $item)
| @mdi($item->displayName()){{ $item->is_bundle ? ' — '.\App\Support\MarkdownEscaper::inline(implode(', ', $order->partLines($item))) : '' }} | {{ $item->qty }} | {{ $money($item->total) }} |
@endforeach
</x-mail::table>

@if ($order->total !== null)
@php($discountLines = \App\Support\OrderDiscountLines::for($order))
@php($pendingDelivery = \App\Services\Delivery\DeliveryPriceText::pending($order))
@if ((float) $order->delivery_price > 0 || $discountLines !== [] || $pendingDelivery !== null)
{{ __('notifications.mail.items_total') }}: {{ $money($order->items_total) }}  
@foreach ($discountLines as $discountLine)
{{ $discountLine['label'] }}: {{ $discountLine['value'] }}  
@endforeach
@if ((float) $order->delivery_price > 0)
{{ __('notifications.mail.delivery_price') }}: {{ $money($order->delivery_price) }}  
@endif
@if ($pendingDelivery !== null)
{{ __('notifications.mail.delivery_price') }}: {{ $pendingDelivery }}  
@endif
@endif
**{{ __('notifications.mail.total') }}: {{ $money($order->total) }}**
<?php foreach (\App\Support\OrderTenderLines::for($order) as $tenderLine): ?>

{{ $tenderLine['label'] }}: {{ $tenderLine['value'] }}
<?php endforeach; ?>
@endif
