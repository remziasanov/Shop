<x-mail::message>
# @mdi($subjectLine)

@mdi($body)

<x-mail::button :url="$url">
{{ __('b2b.credit.mail_open') }}
</x-mail::button>
</x-mail::message>
