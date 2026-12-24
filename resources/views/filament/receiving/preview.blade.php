@php
    use App\Support\Money;

    $money = fn (?int $kopecks): string => $kopecks === null ? '—' : Money::format($kopecks);
@endphp
<div class="space-y-3 text-sm">
    @if ($receipt->update_costs)
        <p class="font-medium">{{ __('receiving.preview.costs', ['changed' => $preview['cost_changes'], 'repriced' => $preview['repriced']]) }}</p>
    @endif

    <div class="overflow-x-auto">
        <table class="w-full text-left">
            <thead>
            <tr>
                <th class="py-1 pr-2">{{ __('receiving.preview.unit') }}</th>
                <th class="py-1 px-2 text-right">{{ __('receiving.preview.stock') }}</th>
                <th class="py-1 px-2 text-right">{{ __('receiving.preview.incoming') }}</th>
                <th class="py-1 px-2 text-right">{{ __('receiving.preview.after') }}</th>
                @if ($receipt->update_costs)
                    <th class="py-1 px-2 text-right">{{ __('receiving.preview.cost') }}</th>
                    <th class="py-1 px-2 text-right">{{ __('receiving.preview.new_cost') }}</th>
                @endif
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
                    <td class="py-1 px-2 text-right">{{ $line['stock'] ?? '—' }}</td>
                    <td class="py-1 px-2 text-right">{{ $line['qty'] }}</td>
                    <td class="py-1 px-2 text-right">{{ $line['after'] ?? '—' }}</td>
                    @if ($receipt->update_costs)
                        <td class="py-1 px-2 text-right">{{ $money($line['cost']) }}</td>
                        <td class="py-1 px-2 text-right">{{ $money($line['new_cost']) }}</td>
                    @endif
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
