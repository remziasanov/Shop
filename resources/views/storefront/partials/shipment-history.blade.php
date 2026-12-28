{{-- TK-06: unified state names, dates and cities only; no text of the delivery service. --}}
<section class="mt-6 rounded-card border border-line p-4" aria-labelledby="shipment-history" data-shipment-history>
    <h2 id="shipment-history" class="text-lg font-semibold">{{ __('shipments.history.title') }}</h2>
    @if ($history['state'] !== null)
        <p class="mt-1 font-medium" data-delivery-state>{{ $history['state'] }}@if ($history['storage_until'] !== null) {{ __('shipments.history.storage_until', ['date' => $history['storage_until']]) }}@endif</p>
    @endif
    <ol class="mt-2 space-y-1 text-sm">
        @foreach ($history['events'] as $event)
            <li><span class="text-muted">{{ $event['date'] }}</span> — {{ $event['label'] }}@if ($event['place'] !== null), {{ $event['place'] }}@endif</li>
        @endforeach
    </ol>
    @if ($history['checked_at'] !== null)
        <p class="mt-2 text-xs text-muted">{{ __('shipments.history.updated', ['date' => $history['checked_at']]) }}</p>
    @endif
    @if ($history['url'] !== null)
        <p class="mt-1"><a href="{{ $history['url'] }}" target="_blank" rel="noopener noreferrer nofollow" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('shipments.history.follow') }}<span class="sr-only">{{ __('a11y.new_tab') }}</span></a></p>
    @endif
</section>
