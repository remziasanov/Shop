<x-mail::message>
@if (isset($templateIntro))
{!! $templateIntro !!}

@else
# {!! __('notifications.mail.greeting', ['name' => \App\Support\MarkdownEscaper::inline($name)]) !!}

{{ __('certificates.mail.text', ['amount' => $amount]) }}

@endif
**{{ __('certificates.mail.code', ['code' => $formattedCode]) }}**

{{ $expires === null ? __('certificates.pdf.no_expiry') : __('certificates.pdf.expires', ['date' => $expires]) }}
@if ($wish !== '')

{!! \App\Support\MarkdownEscaper::escape($wish) !!}
@endif
@if ($checkUrl !== null)

{{ __('certificates.pdf.check', ['url' => $checkUrl]) }}
@endif
@if (isset($templateOutro))

{!! $templateOutro !!}

@endif
</x-mail::message>
