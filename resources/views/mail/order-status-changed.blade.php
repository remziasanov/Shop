<x-mail::message>
@if (isset($templateIntro))
{!! $templateIntro !!}

@else
# {!! __('notifications.mail.greeting', ['name' => \App\Support\MarkdownEscaper::inline($order->customer_name)]) !!}

@endif
{{ __('notifications.mail.status_text', ['number' => $order->number, 'status' => $statusLabel]) }}

<?php if (! empty($accrued)): ?>
{{ $accrued }}

<?php endif; ?>
@if ($order->type === \App\Enums\OrderType::Reservation && $order->reserved_until && $order->status === \App\Enums\OrderStatus::Reserved)
**{{ __('notifications.mail.reserved_until', ['date' => $order->reserved_until->format('d.m.Y H:i')]) }}**

@endif
@if ($tracking !== null)
@include('mail.partials.tracking', ['tracking' => $tracking])

@endif
@if ($reviewUrl !== null)
<x-mail::button :url="$reviewUrl">
{{ __('reviews.request.button') }}
</x-mail::button>

@endif
@if ($order->items->isNotEmpty())
@include('mail.partials.items', ['order' => $order])
@endif
@if (isset($templateOutro))

{!! $templateOutro !!}

@endif
</x-mail::message>
