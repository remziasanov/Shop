<x-mail::message>
@if (isset($templateIntro))
{!! $templateIntro !!}

@else
# {!! __('notifications.mail.greeting', ['name' => \App\Support\MarkdownEscaper::inline($order->customer_name)]) !!}

@endif
{{ __('order_desk.tracking.mail.text', ['number' => $order->number]) }}

@if ($tracking !== null)
@include('mail.partials.tracking', ['tracking' => $tracking])
@endif
@if (isset($templateOutro))

{!! $templateOutro !!}

@endif
</x-mail::message>
