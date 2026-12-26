@php
    use App\Support\Money;
@endphp
<div class="space-y-3 text-sm">
    <div class="overflow-x-auto">
        <table class="w-full text-left">
            <thead>
            <tr>
                <th class="py-1 pr-2">{{ __('returns.preview.position') }}</th>
                <th class="py-1 px-2 text-right">{{ __('returns.preview.qty') }}</th>
                <th class="py-1 px-2">{{ __('returns.preview.action') }}</th>
                <th class="py-1 px-2 text-right">{{ __('returns.preview.amount') }}</th>
                <th class="py-1 px-2 text-right">{{ __('returns.preview.stock') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($preview['lines'] as $line)
                <tr class="border-t border-gray-200 dark:border-white/10">
                    <td class="py-1 pr-2">
                        {{ $line['title'] }}
                        @foreach ($line['warnings'] as $warning)
                            <span class="block text-warning-600 dark:text-warning-400">{{ $warning }}</span>
                        @endforeach
                    </td>
                    <td class="py-1 px-2 text-right">{{ $line['qty'] }}</td>
                    <td class="py-1 px-2">{{ $line['disposition']->label() }}</td>
                    <td class="py-1 px-2 text-right">{{ Money::format($line['amount']) }}</td>
                    <td class="py-1 px-2 text-right">{{ $line['stock'] === null ? '—' : $line['stock'].' → '.$line['after'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <p>{{ __('returns.preview.totals', ['goods' => Money::format($preview['goods']), 'delivery' => Money::format($preview['delivery']), 'refund' => Money::format($preview['refund'])]) }}</p>
<?php if (($preview['certificate'] ?? null) !== null): ?>
    <p>{{ __('returns.tender.preview', ['amount' => Money::format($preview['certificate']['part'])]) }} · {{ __('returns.tender.money', ['amount' => Money::format($preview['refund'] - $preview['certificate']['part'])]) }}</p>
<?php endif; ?>
<?php if (($preview['points'] ?? null) !== null): ?>
    <p data-return-points>{{ __('returns.tender.points', ['restore' => $preview['points']['restore'], 'revoke' => $preview['points']['revoke']]) }}</p>
<?php if ($preview['points']['kept']): ?>
    <p class="text-warning-600">{{ __('returns.tender.points_kept') }}</p>
<?php endif; ?>
<?php endif; ?>
    @if ($preview['applied'] !== [])
        <p class="text-gray-500 dark:text-gray-400">{{ __('returns.preview.applied', ['list' => implode(', ', $preview['applied'])]) }}</p>
    @endif
</div>
