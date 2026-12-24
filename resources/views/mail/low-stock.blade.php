<x-mail::message>
# {{ __('warehouse.digest.title') }}

@foreach (['out', 'low'] as $part)
**{{ __('warehouse.digest.'.$part, ['count' => $digest[$part.'_count']]) }}**

@foreach ($digest[$part] as $line)
- @mdi(\App\Services\Warehouse\LowStockDigest::lineText($line))
@endforeach

@endforeach
@if ($more > 0)
{{ __('warehouse.digest.more', ['count' => $more]) }}

@endif
<x-mail::button :url="$digest['url']">
{{ __('warehouse.digest.open') }}
</x-mail::button>
</x-mail::message>
