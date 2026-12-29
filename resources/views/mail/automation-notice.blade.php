<x-mail::message>
# @md($heading)

@foreach ($lines as $line)
@md($line)

@endforeach
@if ($url !== null)
<x-mail::button :url="$url">
{{ __('automation.notice.open') }}
</x-mail::button>
@endif
</x-mail::message>
