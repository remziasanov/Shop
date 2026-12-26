<x-mail::message>
# {!! __('notifications.mail.greeting', ['name' => \App\Support\MarkdownEscaper::inline($name)]) !!}

{{ __('certificates.mail.text', ['amount' => $amount]) }}

**{{ __('certificates.mail.code', ['code' => $formattedCode]) }}**

{{ $expires === null ? __('certificates.pdf.no_expiry') : __('certificates.pdf.expires', ['date' => $expires]) }}
@if ($wish !== '')

{!! \App\Support\MarkdownEscaper::escape($wish) !!}
@endif
@if ($checkUrl !== null)

{{ __('certificates.pdf.check', ['url' => $checkUrl]) }}
@endif
</x-mail::message>
