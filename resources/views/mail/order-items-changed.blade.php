<x-mail::message>
@if (isset($templateIntro))
{!! $templateIntro !!}

@else
# {!! __('notifications.mail.greeting', ['name' => \App\Support\MarkdownEscaper::inline($order->customer_name)]) !!}

@endif
{{ __('order_edit.mail.text', ['number' => $order->number]) }}

@if ($order->items->isNotEmpty())
@include('mail.partials.items', ['order' => $order])
@endif

{{ __('order_edit.mail.was') }}: {{ $wasTotal }}  
@if ($delta !== null)
{{ __('order_edit.mail.delta') }}: {{ $delta }}  
@endif
**{{ __('order_edit.mail.now') }}: {{ $nowTotal }}**
@if (isset($templateOutro))

{!! $templateOutro !!}

@endif
</x-mail::message>
