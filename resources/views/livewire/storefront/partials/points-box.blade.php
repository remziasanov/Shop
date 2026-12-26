{{-- LP-11: «Баллы» above the certificate field. The number is the only thing the page sends. --}}
<div class="space-y-2 rounded-card border border-line p-3" data-points-box>
    <p class="text-sm font-medium">{{ __('loyalty.box.title') }}</p>
    @if ($points['guest'])
        <p class="text-sm text-ink-mid"><a href="{{ route('customer.login', ['back' => 'checkout']) }}" class="text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('loyalty.box.guest') }}</a></p>
    @elseif ($points['reason'] === 'debt')
        <p class="text-sm text-ink-mid" data-points-reason>{{ __('loyalty.box.debt') }}</p>
    @elseif ($points['reason'] === 'promo')
        <p class="text-sm text-ink-mid" data-points-reason>{{ __('loyalty.box.promo') }}</p>
    @elseif ($points['max'] === 0)
        <p class="text-sm text-ink-mid" data-points-reason>{{ __('loyalty.box.unavailable', ['balance' => $points['balance']]) }}</p>
    @else
        <p class="text-sm text-ink-mid" data-points-available>{{ __('loyalty.box.available', ['balance' => $points['balance'], 'max' => $points['max']]) }}</p>
        <label class="flex min-h-11 cursor-pointer items-center gap-3 text-sm">
            <input type="checkbox" @checked($points['points'] > 0) x-on:change="$wire.setPoints($event.target.checked ? 'all' : 0)" class="h-4 w-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-points-use>
            <span>{{ __('loyalty.box.use') }}</span>
        </label>
        <div class="flex items-center gap-2">
            <label class="sr-only" for="co-points">{{ __('loyalty.box.number') }}</label>
            <input id="co-points" type="number" min="0" max="{{ $points['max'] }}" step="1" inputmode="numeric" autocomplete="off" value="{{ $points['points'] === 0 ? '' : $points['points'] }}" wire:key="points-{{ $points['points'] }}"
                   x-on:change="$wire.setPoints($event.target.value)" x-on:keydown.enter.prevent="$wire.setPoints($event.target.value)" placeholder="{{ __('loyalty.box.number') }}"
                   class="min-h-11 w-40 rounded-btn border border-line-strong px-3 py-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-points-input>
        </div>
    @endif
</div>
