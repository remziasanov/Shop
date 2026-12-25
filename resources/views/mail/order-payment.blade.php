<x-mail::message>
@if (isset($templateIntro))
{!! $templateIntro !!}

@else
# {!! __('notifications.mail.greeting', ['name' => \App\Support\MarkdownEscaper::inline($order->customer_name)]) !!}

@endif
{{ __($refund ? 'payments.mail.refund_text' : 'payments.mail.paid_text', ['number' => $order->number, 'amount' => $amountText]) }}

{{ __('payments.paid_of', ['paid' => $paidText, 'total' => $totalText]) }}  
@if ($hasRemainder)
{{ __('payments.remaining', ['amount' => $remaining]) }}  
@endif

{{ __('payments.not_receipt') }}
@if (isset($templateOutro))

{!! $templateOutro !!}

@endif
</x-mail::message>
