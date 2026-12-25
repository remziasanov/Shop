<x-mail::message>
# {!! __('notifications.mail.greeting', ['name' => \App\Support\MarkdownEscaper::inline($order->customer_name)]) !!}

{{ __('order_desk.tracking.mail.text', ['number' => $order->number]) }}

@if ($tracking !== null)
@include('mail.partials.tracking', ['tracking' => $tracking])
@endif
</x-mail::message>
