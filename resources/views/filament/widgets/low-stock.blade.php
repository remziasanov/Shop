@php($summary = $this->summary())
<x-filament-widgets::widget>
    <x-filament::section :heading="__('warehouse.widget.heading')">
        <div class="space-y-3 text-sm">
            <div class="flex flex-wrap gap-6">
                <a href="{{ $this->listUrl('low') }}" class="font-medium text-warning-600 hover:underline dark:text-warning-400">{{ __('warehouse.widget.low') }}: {{ $summary['low'] }}</a>
                <a href="{{ $this->listUrl('out') }}" class="font-medium text-danger-600 hover:underline dark:text-danger-400">{{ __('warehouse.widget.out') }}: {{ $summary['out'] }}</a>
            </div>

            @forelse ($summary['items'] as $item)
                <p class="flex flex-wrap justify-between gap-2">
                    <a href="{{ $this->productUrl($item['product_id']) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $item['sku'] }} — {{ $item['name'] }}</a>
                    <span class="text-gray-500 dark:text-gray-400">{{ __('warehouse.widget.available', ['available' => $item['available'], 'threshold' => $item['threshold']]) }}</span>
                </p>
            @empty
                <p class="text-gray-500 dark:text-gray-400">{{ __('warehouse.widget.empty') }}</p>
            @endforelse

            <a href="{{ $this->listUrl('reorder') }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ __('warehouse.widget.open') }}</a>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
