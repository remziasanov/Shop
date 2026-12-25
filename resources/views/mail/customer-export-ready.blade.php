<x-mail::message>
@if (isset($templateIntro))
{!! $templateIntro !!}

@else
# {!! __('account.mail.greeting', ['name' => \App\Support\MarkdownEscaper::inline($name)]) !!}

@endif
{{ __('customer_export.mail.text', ['format' => $format, 'until' => $until]) }}

<x-mail::button :url="$url">
{{ __('customer_export.mail.button') }}
</x-mail::button>

{{ __('customer_export.mail.login_hint') }}
@if (isset($templateOutro))

{!! $templateOutro !!}

@endif
</x-mail::message>
