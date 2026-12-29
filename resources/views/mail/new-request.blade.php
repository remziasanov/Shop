<x-mail::message>
# {{ __('notifications.mail.new_subject', ['type' => mb_strtolower($order->type->label()), 'number' => $order->number]) }}

{{ __('notifications.mail.customer') }}: @mdi($order->customer_name)  
{{ __('notifications.mail.phone') }}: @mdi($order->customer_phone)  
{{ __('notifications.mail.channel') }}: {{ $order->channel->label() }}  
@if (filled($order->customer_email))
{{ __('notifications.mail.email') }}: @mdi($order->customer_email)  
@endif
<?php if ($order->companyName() !== null) { ?>
{{ __('b2b.companies.notify.company') }}: @mdi($order->companyName())  
<?php } ?>
@if ($order->type === \App\Enums\OrderType::Reservation && $order->reserved_until)
{{ __('notifications.mail.reserved_until', ['date' => $order->reserved_until->format('d.m.Y H:i')]) }}  
@endif
@if (filled($order->delivery_method))
{{ __('notifications.mail.delivery') }}: @mdi($order->delivery_method)@if (filled($order->delivery_address)), @mdi($order->delivery_address)@endif  
@endif
@if (app(\App\Services\Delivery\DeliveryNotice::class)->preliminary($order))
{{ __('delivery.order.unconfirmed') }}  
@endif
@if (filled($order->customer_comment))
{{ __('notifications.mail.comment') }}: @md($order->customer_comment)
@endif

@if ($order->items->isNotEmpty())
@include('mail.partials.items', ['order' => $order])
@endif

<x-mail::button :url="$adminUrl">
{{ __('notifications.mail.open') }}
</x-mail::button>
</x-mail::message>
