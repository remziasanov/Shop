<div class="space-y-4 text-sm">
    @if ($error)
        <p class="text-warning-600">{{ $error }}</p>
    @endif

    @if ($result === null)
        <p class="text-gray-500 dark:text-gray-400">{{ __('discounts.preview.empty') }}</p>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-start divide-y divide-gray-200 dark:divide-white/10">
                <thead>
                    <tr class="font-medium text-gray-950 dark:text-white">
                        <th class="px-3 py-2 text-start">{{ __('discounts.preview.product') }}</th>
                        <th class="px-3 py-2 text-end">{{ __('discounts.preview.price') }}</th>
                        <th class="px-3 py-2 text-end">{{ __('discounts.preview.qty') }}</th>
                        <th class="px-3 py-2 text-start">{{ __('discounts.preview.discounts') }}</th>
                        <th class="px-3 py-2 text-end">{{ __('discounts.preview.rest') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($result['rows'] as $row)
                        <tr>
                            <td class="px-3 py-2">{{ $row['name'] }}</td>
                            <td class="px-3 py-2 text-end whitespace-nowrap">{{ $row['price'] }}</td>
                            <td class="px-3 py-2 text-end">{{ $row['qty'] }}</td>
                            <td class="px-3 py-2">
                                @foreach ($row['rules'] as $line)<div>{{ $line }}</div>@endforeach
                                @if ($row['promo'])<div>{{ __('discounts.preview.promo') }}: {{ $row['promo'] }}</div>@endif
                                @if ($row['clipped'])<div class="text-warning-600">{{ __('discounts.preview.clipped') }}</div>@endif
                                @if ($row['below_cost'])<div class="text-danger-600">{{ __('discounts.preview.below_cost') }}</div>@endif
                            </td>
                            <td class="px-3 py-2 text-end whitespace-nowrap">{{ $row['rest'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @foreach ($result['rules'] as $rule)
            <p>{{ $rule['name'] }}: −{{ $rule['amount'] }}</p>
        @endforeach

        @if ($result['skipped'] !== [])
            <ul class="text-gray-500 dark:text-gray-400">
                @foreach ($result['skipped'] as $skip)
                    <li>{{ $skip['name'] }} — {{ $skip['reason'] }}</li>
                @endforeach
            </ul>
        @endif

        @if ($result['variants'])
            <p>{{ __('discounts.preview.variant_a') }}: −{{ $result['variants']['a'] }}. {{ __('discounts.preview.variant_b') }}: {{ $result['variants']['b'] === null ? '—' : '−'.$result['variants']['b'] }}.
                {{ __('discounts.preview.chosen_'.$result['variants']['chosen']) }}@if ($result['variants']['message']) ({{ $result['variants']['message'] }})@endif</p>
        @endif

        <p class="text-lg font-semibold">{{ __('discounts.preview.total') }}: {{ $result['total'] }}</p>
    @endif
</div>
