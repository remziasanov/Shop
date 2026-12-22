<div class="space-y-1 text-sm" data-indexnow-state>
    <p data-indexnow-queued>{{ __('indexnow.state.queued', ['count' => $queued]) }}</p>
    <p data-indexnow-today>{{ __('indexnow.state.today', ['count' => $today]) }}</p>
    <p data-indexnow-last>
        @if ($lastAt === null)
            {{ __('indexnow.state.never') }}
        @else
            {{ __('indexnow.state.last', ['time' => $lastAt, 'code' => $code ?? __('indexnow.state.no_answer')]) }}
        @endif
    </p>

    @if ($pausedUntil !== null)
        <p class="text-danger-600" data-indexnow-paused>{{ __('indexnow.state.paused', ['time' => $pausedUntil, 'code' => $code ?? '—']) }}</p>
    @endif
</div>
