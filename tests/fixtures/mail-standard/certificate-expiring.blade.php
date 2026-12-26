<x-mail::message>
{{ __('certificates.mail.expiring_text', $values) }}
@if ($checkUrl !== null)

{{ __('certificates.pdf.check', ['url' => $checkUrl]) }}
@endif
</x-mail::message>
