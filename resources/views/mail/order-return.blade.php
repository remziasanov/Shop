<x-mail::message>
@if (isset($templateIntro))
{!! $templateIntro !!}

@else
# {!! __('notifications.mail.greeting', ['name' => \App\Support\MarkdownEscaper::inline($order->customer_name)]) !!}

@endif
{{ __('returns.mail.text', ['return' => $returnNumber, 'date' => $date, 'number' => $order->number]) }}

@foreach ($lines as $line)
- {!! $line !!}
@endforeach

**{{ __('returns.mail.amount', ['amount' => $amount]) }}**
<?php foreach ($splitLines as $splitLine): ?>

{{ $splitLine }}
<?php endforeach; ?>

@if ($moneyText !== '')
{!! \App\Support\MarkdownEscaper::escape($moneyText) !!}
@endif

{{ __('payments.not_receipt') }}
@if (isset($templateOutro))

{!! $templateOutro !!}

@endif
</x-mail::message>
