<x-mail::message>
@if (isset($templateIntro))
{!! $templateIntro !!}

@else
# {!! __('account.mail.greeting', ['name' => \App\Support\MarkdownEscaper::inline($name)]) !!}

@endif
@if ($approved)
{!! __('wholesale.mail.approved_text', ['group' => \App\Support\MarkdownEscaper::inline($groupName)]) !!}

{{ __('wholesale.mail.available_title') }}

@foreach ($available as $line)
- @mdi($line)
@endforeach

<x-mail::button :url="$url">
{{ __('wholesale.mail.approved_button') }}
</x-mail::button>
@else
{{ __('wholesale.mail.rejected_text') }}

**{{ __('wholesale.mail.reason') }}:** @md($reason)

{{ __('wholesale.mail.reapply') }}

<x-mail::button :url="$url">
{{ __('wholesale.mail.rejected_button') }}
</x-mail::button>
@endif
@if (isset($templateOutro))

{!! $templateOutro !!}

@endif
</x-mail::message>
