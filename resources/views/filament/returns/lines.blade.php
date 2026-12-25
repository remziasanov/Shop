@php
    use App\Enums\ReturnDisposition;
    use App\Services\Returns\ReturnService;

    $path = $getStatePath();
    $lines = (array) $getState();
    $dispositions = ReturnDisposition::options();
    $shownBundle = null;
@endphp
<div class="rl" x-data="{
    hint(qty, net, sold, returned, used) {
        qty = parseInt(qty, 10);

        if (! (qty > 0)) {
            return '—';
        }

        const value = returned + qty >= sold ? Math.max(0, net - used) : Math.floor(net * qty / sold);

        return (value / 100).toLocaleString('ru-RU', { minimumFractionDigits: value % 100 ? 2 : 0, maximumFractionDigits: 2 }).replace(/\u00a0/g, '\u202f') + '\u00a0₽';
    },
}">
    <style>
        .rl-line { display: grid; grid-template-columns: 1fr; gap: .5rem; padding: .75rem 0; border-bottom: 1px solid rgba(128, 128, 128, .22); }
        .rl-head { grid-column: 1 / -1; font-size: .875rem; overflow-wrap: anywhere; }
        .rl-muted { opacity: .65; }
        .rl label { display: block; min-width: 0; font-size: .875rem; }
        .rl input, .rl select { width: 100%; margin-top: .25rem; padding: .375rem .625rem; border: 1px solid rgba(128, 128, 128, .4); border-radius: .5rem; background: transparent; color: inherit; font-size: 1rem; }
        .rl option { color: initial; }
        @media (min-width: 768px) { .rl-line { grid-template-columns: 8rem 1fr 14rem; } }
    </style>

    @if ($hidden > 0)
        <p role="alert" class="rl-head" data-return-limit>{{ __('returns.form.too_many', ['max' => ReturnService::MAX_LINES, 'hidden' => $hidden]) }}</p>
    @endif

    @foreach ($lines as $index => $line)
        @continue(! is_int($index))
        @php
            $componentId = (int) ($line['order_item_component_id'] ?? 0);
            $state = $states[$componentId > 0 ? 'c'.$componentId : (int) ($line['order_item_id'] ?? 0)] ?? null;
        @endphp
        @continue($state === null)
        @if ($state->component !== null && $shownBundle !== $state->item->id)
            @php $shownBundle = $state->item->id; @endphp
            {{-- BN-42: a bundle line: the whole number of bundles fills every component. --}}
            <div class="rl-head rl-line" wire:key="return-bundle-{{ $state->item->id }}" data-return-bundle>
                <div class="rl-head">
                    <strong>{{ $state->item->sku }} — {{ $state->item->displayName() }}</strong>
                    <div class="rl-muted">{{ __('returns.form.bundle_hint') }}</div>
                </div>
                <label>{{ __('returns.fields.bundles') }}
                    <input type="number" inputmode="numeric" min="0" step="1" max="{{ $state->item->qty }}"
                           x-on:input="$root.querySelectorAll('[data-bundle=&quot;{{ $state->item->id }}&quot;]').forEach(function (input) { input.value = Math.min((parseInt($el.value, 10) || 0) * input.dataset.unit, input.max); input.dispatchEvent(new Event('input', { bubbles: true })); })">
                </label>
            </div>
        @endif
        <div class="rl-line" wire:key="return-line-{{ $state->key() }}" x-data="{ qty: {{ (int) ($line['qty'] ?? 0) }} }">
            <div class="rl-head">
                <strong>{{ $state->sku() }} — {{ $state->name() }}</strong>
                <div class="rl-muted">
                    {{ __('returns.form.line_state', ['sold' => $state->sold(), 'returned' => $state->returned, 'available' => $state->available()]) }}
                    @if ($state->gone) {{ __('returns.warnings.gone_short') }} @endif
                </div>
            </div>
            <label>{{ __('returns.fields.qty') }}
                <input type="number" inputmode="numeric" min="0" step="1" max="{{ $state->available() }}" wire:model="{{ $path }}.{{ $index }}.qty"
                       @if ($state->component !== null) data-bundle="{{ $state->item->id }}" data-unit="{{ $state->component->unit_qty }}" @endif
                       x-on:input="qty = $el.value; $wire.$set('{{ $path }}.{{ $index }}.amount', null, false)">
            </label>
            <label>{{ __('returns.fields.disposition') }}
                <select wire:model="{{ $path }}.{{ $index }}.disposition">
                    @foreach ($dispositions as $value => $label)
                        @continue($state->gone && $value !== ReturnDisposition::WriteOff->value)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>{{ __('returns.fields.amount') }}, ₽
                <input type="number" inputmode="decimal" min="0" step="0.01" wire:model="{{ $path }}.{{ $index }}.amount" @readonly(! $mayReduce)>
                <span class="rl-muted">{{ __('returns.form.by_calculation') }} <span x-text="hint(qty, {{ $state->net }}, {{ $state->sold() }}, {{ $state->returned }}, {{ $state->calculated }})"></span></span>
            </label>
        </div>
    @endforeach
</div>
