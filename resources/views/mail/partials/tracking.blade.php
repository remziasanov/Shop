{{ __('order_desk.tracking.carrier') }}: @mdi($tracking['carrier'] ?? '—')  
{{ __('order_desk.tracking.number') }}: @mdi($tracking['number'])  
@if ($tracking['url'] !== null)

<a href="{{ $tracking['url'] }}" target="_blank" rel="noopener noreferrer nofollow">{{ __('order_desk.tracking.follow') }}</a>  
{{-- The plain-text part loses the tag above with its address. --}}
@mdi($tracking['url'])
@endif
