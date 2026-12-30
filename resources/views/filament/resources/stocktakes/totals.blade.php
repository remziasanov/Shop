<x-filament::section :heading="__('stocktaking.report.totals')">
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); gap: 1rem;">
        @foreach (['surplus', 'shortage'] as $side)
            <div>
                <div class="text-sm">{{ __('stocktaking.report.'.$side) }}</div>
                <strong>{{ __('stocktaking.report.side', ['positions' => $totals[$side.'_positions'], 'units' => $totals[$side.'_units']]) }}</strong>
                <div>{{ \App\Support\Money::format($totals[$side.'_sum']) }}</div>
            </div>
        @endforeach
        <div><div class="text-sm">{{ __('stocktaking.report.uncounted') }}</div><strong>{{ $totals['uncounted'] }}</strong></div>
        @if ($totals['uncounted_gone'] > 0)
            <div><div class="text-sm">{{ __('stocktaking.report.uncounted_gone') }}</div><strong>{{ $totals['uncounted_gone'] }}</strong></div>
        @endif
        @if ($totals['problem'] > 0)
            <div><div class="text-sm">{{ __('stocktaking.report.problem') }}</div><strong>{{ $totals['problem'] }}</strong></div>
        @endif
        <div><div class="text-sm">{{ __('stocktaking.report.without_cost') }}</div><strong>{{ $totals['without_cost_percent'] }}%</strong></div>
    </div>
</x-filament::section>
