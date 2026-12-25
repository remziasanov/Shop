<div>
    @if ($result !== null)
        @if ($result['status'] === 'pending')
            <p wire:poll.5s class="text-sm">{{ __('segments.preview.pending') }}</p>
        @elseif ($result['status'] === 'done')
            <p class="text-sm font-medium">{{ __('segments.preview.count', ['count' => $result['count']]) }}</p>
            @if ($result['sample'] !== [])
                <ul class="text-sm">
                    @foreach ($result['sample'] as $person)
                        <li>{{ $person['name'] }} · {{ $person['email'] }}</li>
                    @endforeach
                </ul>
            @endif
        @else
            <p class="text-sm">{{ __('segments.preview.'.$result['status']) }}</p>
        @endif
    @endif
</div>
