<x-mail::message>
# {!! __('notifications.mail.greeting', ['name' => \App\Support\MarkdownEscaper::inline($order->customer_name)]) !!}

{{ __('returns.mail.text', ['return' => $returnNumber, 'date' => $date, 'number' => $order->number]) }}

@foreach ($lines as $line)
- {!! $line !!}
@endforeach

**{{ __('returns.mail.amount', ['amount' => $amount]) }}**

@if ($moneyText !== '')
{!! \App\Support\MarkdownEscaper::escape($moneyText) !!}
@endif

{{ __('payments.not_receipt') }}
</x-mail::message>
