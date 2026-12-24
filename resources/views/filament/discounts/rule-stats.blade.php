@props(['summary' => [], 'days' => []])

<div class="space-y-6 text-sm">
    <dl class="grid grid-cols-2 gap-4 md:grid-cols-4">
        @foreach (['orders' => $summary['orders'], 'discount' => $summary['discount'], 'revenue' => $summary['revenue'], 'average' => $summary['average']] as $key => $value)
            <div>
                <dt class="text-gray-500 dark:text-gray-400">{{ __('discounts.admin.stats.'.$key) }}</dt>
                <dd class="text-lg font-semibold text-gray-950 dark:text-white">{{ $value }}</dd>
            </div>
        @endforeach
    </dl>

    @if (count($days) > 0)
        <div class="overflow-x-auto">
            <table class="w-full text-start divide-y divide-gray-200 dark:divide-white/10">
                <thead>
                    <tr class="font-medium text-gray-950 dark:text-white">
                        <th class="px-3 py-2 text-start">{{ __('discounts.admin.stats.day') }}</th>
                        <th class="px-3 py-2 text-start"></th>
                        <th class="px-3 py-2 text-end">{{ __('discounts.admin.stats.orders') }}</th>
                        <th class="px-3 py-2 text-end">{{ __('discounts.admin.stats.discount') }}</th>
                        <th class="px-3 py-2 text-end">{{ __('discounts.admin.stats.revenue') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @php($max = max(1, ...array_column($days, 'orders')))
                    @foreach ($days as $day)
                        <tr>
                            <td class="px-3 py-2 whitespace-nowrap">{{ $day['day'] }}</td>
                            <td class="w-1/3 px-3 py-2"><div class="h-2 rounded bg-primary-500" style="width: {{ max(2, (int) round($day['orders'] * 100 / $max)) }}%"></div></td>
                            <td class="px-3 py-2 text-end">{{ $day['orders'] }}</td>
                            <td class="px-3 py-2 whitespace-nowrap text-end">{{ $day['discount'] }}</td>
                            <td class="px-3 py-2 whitespace-nowrap text-end">{{ $day['revenue'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p class="text-gray-500 dark:text-gray-400">{{ __('discounts.admin.stats.empty') }}</p>
    @endif
</div>
