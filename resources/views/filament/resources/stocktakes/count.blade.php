<x-filament-panels::page>
    <x-filament::section>
        <form wire:submit="scan" style="display: flex; flex-wrap: wrap; gap: .5rem; align-items: flex-end;">
            <label style="flex: 1 1 14rem; min-width: 0;">
                <span class="text-sm">{{ __('stocktaking.count.scan') }}</span>
                <x-filament::input.wrapper>
                    <x-filament::input type="text" wire:model="code" autocomplete="off" enterkeyhint="done" x-init="$el.focus()" />
                </x-filament::input.wrapper>
            </label>
            <x-filament::button type="submit">{{ __('stocktaking.count.add') }}</x-filament::button>
        </form>
        @if ($scanResult !== null)
            <p role="status" style="margin-top: .75rem; overflow-wrap: anywhere;">
                <x-filament::badge :color="$scanFound ? 'success' : 'danger'">{{ $scanResult }}</x-filament::badge>
            </p>
        @endif
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
