<x-mail::message>
@if (isset($templateIntro))
{!! $templateIntro !!}

@endif
{{ __('loyalty.reminder.text', $values) }}

<x-mail::button :url="$values['account_url']">
{{ __('loyalty.reminder.button') }}
</x-mail::button>
@if (isset($templateOutro))

{!! $templateOutro !!}

@endif
</x-mail::message>
