<x-filament-panels::page>
    @include('filament.resources.stocktakes.totals', ['totals' => $this->totals()])

    <x-filament::tabs>
        @foreach (\App\Services\Warehouse\StocktakeReport::TABS as $name)
            <x-filament::tabs.item :active="$tab === $name" wire:click="showTab('{{ $name }}')">
                {{ __('stocktaking.report.tabs.'.$name) }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    {{ $this->table }}
</x-filament-panels::page>
