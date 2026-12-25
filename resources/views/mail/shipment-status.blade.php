<x-mail::message>
@if (isset($templateIntro))
{!! $templateIntro !!}

@else
# {!! __('notifications.mail.greeting', ['name' => \App\Support\MarkdownEscaper::inline($order->customer_name)]) !!}

@endif
@forelse ($lines as $line)
{!! \App\Support\MarkdownEscaper::inline($line) !!}

@empty
{!! \App\Support\MarkdownEscaper::inline(__('shipments.notify.arrived_plain', ['carrier' => (string) $order->shipping_carrier_name])) !!}

@endforelse
@if ($tracking !== null)
@include('mail.partials.tracking', ['tracking' => $tracking])
@endif
@if (isset($templateOutro))

{!! $templateOutro !!}

@endif
</x-mail::message>
