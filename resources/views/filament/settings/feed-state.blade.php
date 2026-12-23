<div class="space-y-1 text-sm" data-feed-state>
    <p>{{ __('feed.state.address') }}: <span class="break-all font-mono" data-feed-url>{{ $url }}</span></p>

    @foreach ($warnings as $warning)
        <p class="text-warning-600" data-feed-warning>{{ $warning }}</p>
    @endforeach

    @if ($build === null)
        <p class="text-gray-500">{{ __('feed.state.never') }}</p>
    @else
        <p data-feed-last>
            {{ __('feed.state.last') }}: {{ $build->started_at->timezone(config('app.timezone'))->format('d.m.Y H:i') }},
            {{ $build->status->label() }} ({{ $build->trigger->label() }})
        </p>
        <p>
            {{ __('feed.state.offers', ['count' => $build->offers_count]) }}
            @if ($build->bytes !== null)
                · {{ __('feed.state.size', ['size' => (int) ceil($build->bytes / 1024)]) }}
            @endif
        </p>

        @if ($skipped !== '')
            <p data-feed-skipped>{{ __('feed.state.skipped', ['list' => $skipped]) }}</p>
        @endif

        @if ($build->error !== null)
            <p class="text-danger-600">{{ __('feed.state.error', ['error' => $build->error]) }}</p>
        @endif
    @endif
</div>
