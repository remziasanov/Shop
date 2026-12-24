<x-mail::message>
# {{ __('reviews.staff.title') }}

**@mdi($review->product->name)**

{{ __('reviews.rating_of', ['rating' => $review->rating]) }}

@if ($text !== '')
@md($text)

@endif
@if (($review->flags ?? []) !== [])
{{ __('reviews.staff.flags', ['flags' => implode(', ', array_map(fn (string $flag): string => \App\Enums\ReviewFlag::from($flag)->label(), $review->flags))]) }}

@endif
<x-mail::button :url="$url">
{{ __('reviews.staff.open') }}
</x-mail::button>
</x-mail::message>
