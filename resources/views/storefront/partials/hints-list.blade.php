{{-- AH-06: the drop-down of the address hints (resources/js/app.js, «addressHints»). Kept out of Livewire updates. --}}
<div wire:ignore class="relative">
    <ul x-cloak x-show="open" id="{{ $config['list'] }}" role="listbox" aria-label="{{ __('delivery.hints.list') }}" class="absolute inset-x-0 top-1 z-30 max-h-72 overflow-y-auto rounded-card border border-line-strong bg-surface shadow-lg" data-address-hints>
        <template x-for="(item, index) in items" :key="index">
            <li role="option" :id="'{{ $config['list'] }}-' + index" :aria-selected="index === active ? 'true' : 'false'"
                :class="index === active ? 'bg-surface-2' : ''" x-on:mousedown.prevent="pick(index)" x-text="item.text"
                class="flex min-h-11 cursor-pointer items-center px-3 py-2 text-sm"></li>
        </template>
    </ul>
</div>
