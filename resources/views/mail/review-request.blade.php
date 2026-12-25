<x-mail::message>
# {{ __('reviews.request.title', ['number' => $order->number]) }}

@if (isset($templateIntro))
{!! $templateIntro !!}

@else
{{ __('reviews.request.intro') }}

@endif
@foreach ($links as $link)
@if ($link['image'] !== null)
<img src="{{ $link['image'] }}" alt="" width="120" style="display:block">

@endif
**@mdi($link['name'])**

<x-mail::button :url="$link['url']">
{{ __('reviews.request.button') }}
</x-mail::button>

@endforeach
@if (isset($templateOutro))

{!! $templateOutro !!}

@endif
[{{ __('reviews.request.unsubscribe') }}]({!! $unsubscribe !!})
</x-mail::message>
