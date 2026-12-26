@php
    use App\Services\Reports\ReportPeriod;
    use App\Support\Money;
@endphp

<x-filament-panels::page>
    <x-filament::section>
        <div style="display: flex; flex-wrap: wrap; gap: 1rem; align-items: end">
            <label>
                <span style="display: block">{{ __('reports.filters.period') }}</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="period">
                        @foreach (ReportPeriod::PRESETS as $preset)
                            <option value="{{ $preset }}">{{ __('reports.presets.'.$preset) }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
            @if ($range->preset === 'custom')
                @foreach (['from', 'to'] as $field)
                    <label>
                        <span style="display: block">{{ __('reports.filters.'.$field) }}</span>
                        <x-filament::input.wrapper>
                            <x-filament::input type="date" wire:model.live="{{ $field }}" />
                        </x-filament::input.wrapper>
                    </label>
                @endforeach
            @endif
        </div>
        <p style="margin-top: .75rem">{{ $range->from->format('d.m.Y') }} – {{ $range->to->format('d.m.Y') }}</p>
    </x-filament::section>

<?php if ($certificates !== null): ?>
    <x-filament::section :heading="__('certificates.plural')">
        <dl style="display: grid; gap: .5rem; grid-template-columns: 1fr max-content" data-liabilities-certificates>
            <dt>{{ __('reports.liabilities.issued') }}</dt>
            <dd>{{ __('reports.liabilities.count_amount', ['count' => $certificates['issued']['count'], 'amount' => Money::format($certificates['issued']['amount'])]) }}</dd>
            @foreach ($certificates['issued']['basis'] as $basis)
                <dt style="padding-left: 1rem">{{ $basis['label'] }}</dt>
                <dd>{{ __('reports.liabilities.count_amount', ['count' => $basis['count'], 'amount' => Money::format($basis['amount'])]) }}</dd>
            @endforeach
            @foreach (['redeemed', 'returned', 'expired', 'adjusted'] as $key)
                <dt>{{ __('reports.liabilities.'.$key) }}</dt>
                <dd>{{ Money::format($certificates[$key]) }}</dd>
            @endforeach
            <dt style="font-weight: 700">{{ __('reports.liabilities.outstanding') }}</dt>
            <dd style="font-weight: 700">{{ __('reports.liabilities.count_amount', ['count' => $certificates['outstanding']['count'], 'amount' => Money::format($certificates['outstanding']['amount'])]) }}</dd>
            <dt>{{ __('reports.liabilities.voided') }}</dt>
            <dd>{{ Money::format($certificates['voided']) }}</dd>
        </dl>
    </x-filament::section>
<?php endif; ?>
<?php if ($points !== null): ?>
    <x-filament::section :heading="__('loyalty.liabilities.title')">
        <dl style="display: grid; gap: .5rem; grid-template-columns: 1fr max-content" data-liabilities-points>
            @foreach (['accrued', 'spent', 'restored', 'revoked', 'expired', 'adjusted', 'referrals', 'balance', 'pending', 'debt'] as $key)
                <dt>{{ __('loyalty.liabilities.'.$key) }}</dt>
                <dd>{{ $points[$key] }}</dd>
            @endforeach
            <dt style="font-weight: 700">{{ __('loyalty.liabilities.owed') }}</dt>
            <dd style="font-weight: 700">{{ Money::format(($points['balance'] + $points['pending']) * 100) }}</dd>
            <dt>{{ __('loyalty.liabilities.expiring') }}</dt>
            <dd>{{ $points['expiring'] }}</dd>
        </dl>
    </x-filament::section>
<?php endif; ?>
</x-filament-panels::page>
