<x-mail::message>
@if (isset($templateIntro))
{!! $templateIntro !!}

@endif
{{ __('certificates.mail.expiring_text', $values) }}
@if ($checkUrl !== null)

{{ __('certificates.pdf.check', ['url' => $checkUrl]) }}
@endif
@if (isset($templateOutro))

{!! $templateOutro !!}

@endif
</x-mail::message>
