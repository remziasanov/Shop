<x-filament-panels::page>
    @php
        $stocktake = $this->stocktake();
        $running = $this->isRunning();
        $percent = $stocktake->progress_total > 0 ? min(100, intdiv($stocktake->progress_done * 100, $stocktake->progress_total)) : 0;
    @endphp

    <div @if ($running) wire:poll.2s @endif style="display: flex; flex-direction: column; gap: 1.5rem;">
        <x-filament::section>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr)); gap: 1rem;">
                <div>
                    <div class="fi-color-gray text-sm">{{ __('stocktaking.fields.status') }}</div>
                    <x-filament::badge :color="\App\Filament\Resources\Stocktakes\StocktakeResource::statusColor($stocktake->status)">{{ $stocktake->status->label() }}</x-filament::badge>
                </div>
                <div><div class="text-sm">{{ __('stocktaking.fields.scope') }}</div><strong>{{ $this->scopeLabel() }}</strong></div>
                <div><div class="text-sm">{{ __('stocktaking.fields.snapshot_at') }}</div><strong>{{ $stocktake->snapshot_at?->format('d.m.Y H:i') ?? '—' }}</strong></div>
                <div><div class="text-sm">{{ __('stocktaking.fields.counted') }}</div><strong>{{ $stocktake->lines_counted }} / {{ $stocktake->lines_total }}</strong></div>
                <div><div class="text-sm">{{ __('stocktaking.fields.uncounted') }}</div><strong>{{ $stocktake->uncounted->label() }}</strong></div>
                @if ($stocktake->file_name)
                    <div style="overflow-wrap: anywhere;"><div class="text-sm">{{ __('stocktaking.upload.file') }}</div><strong>{{ $stocktake->file_name }}</strong></div>
                @endif
                @if ($stocktake->posted_at)
                    <div><div class="text-sm">{{ __('stocktaking.fields.posted_at') }}</div><strong>{{ $stocktake->posted_at->format('d.m.Y H:i') }}</strong></div>
                @endif
            </div>
            @if ($stocktake->comment)
                <p style="margin-top: 1rem;">{{ $stocktake->comment }}</p>
            @endif
        </x-filament::section>

        @if ($stocktake->error)
            <x-filament::section>
                <strong>{{ __('stocktaking.errors.last') }}:</strong> {{ $stocktake->error }}
            </x-filament::section>
        @endif

        @if ($stocktake->status === \App\Enums\StocktakeStatus::Draft && ($changed = $this->ordersChangedCount()) > 0)
            <x-filament::section>
                <x-filament::badge color="warning">{{ __('stocktaking.orders_changed.notice', ['count' => $changed]) }}</x-filament::badge>
            </x-filament::section>
        @endif

        @if ($running)
            <x-filament::section :heading="$stocktake->status === \App\Enums\StocktakeStatus::Posting ? __('stocktaking.progress.posting') : ($stocktake->file_path ? __('stocktaking.progress.file') : __('stocktaking.progress.snapshot'))">
                <div x-data="{
                        running: false,
                        async run() {
                            this.running = true;
                            while (await $wire.processStep()) {}
                            this.running = false;
                        },
                     }">
                    <div role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $percent }}"
                         style="height: .75rem; border-radius: .5rem; background: rgba(120,120,120,.2); overflow: hidden;">
                        <div style="height: 100%; width: {{ $percent }}%; background: var(--primary-600);"></div>
                    </div>
                    <p style="margin-top: .5rem;">{{ __('stocktaking.progress.rows', ['done' => $stocktake->progress_done, 'total' => $stocktake->progress_total]) }}</p>
                    <p x-show="running" x-cloak>{{ __('stocktaking.progress.dont_close') }}</p>
                    @if ($this->needsFallback() && $this->mayContinue())
                        <div x-show="! running" style="margin-top: .75rem;">
                            <p style="margin-bottom: .5rem;">{{ __('stocktaking.progress.stalled') }}</p>
                            <x-filament::button color="warning" x-on:click="run()">{{ __('stocktaking.progress.browser') }}</x-filament::button>
                        </div>
                    @endif
                </div>
            </x-filament::section>
        @elseif ($this->mayReadBook())
            @php($totals = $this->totals())
            @include('filament.resources.stocktakes.totals', ['totals' => $totals])
        @endif

        @if ($stocktake->status === \App\Enums\StocktakeStatus::Posted)
            @php($over = $this->overReserved())
            @if ($over !== [])
                <x-filament::section :heading="__('stocktaking.over_reserved')">
                    <ul>
                        @foreach ($over as $row)
                            <li>{{ $row['sku'] }} — {{ $row['name'] }} {{ $row['variant_label'] }}: {{ __('stocktaking.over_reserved_line', ['stock' => $row['stock'], 'reserved' => $row['reserved']]) }}</li>
                        @endforeach
                    </ul>
                </x-filament::section>
            @endif
        @endif
    </div>
</x-filament-panels::page>
