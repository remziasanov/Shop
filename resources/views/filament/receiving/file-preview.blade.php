<div class="space-y-3 text-sm">
    <p class="font-medium">{{ __('receiving.file.summary', ['valid' => $valid, 'errors' => $invalid]) }}</p>

    <div class="overflow-x-auto max-h-96">
        <table class="w-full text-left">
            <thead>
            <tr>
                <th class="py-1 pr-2">{{ __('receiving.file.row') }}</th>
                <th class="py-1 px-2">{{ __('receiving.file.columns.sku') }}</th>
                <th class="py-1 px-2">{{ __('receiving.file.unit') }}</th>
                <th class="py-1 px-2 text-right">{{ __('receiving.file.columns.qty') }}</th>
                <th class="py-1 px-2 text-right">{{ __('receiving.file.columns.price') }}</th>
                <th class="py-1 px-2">{{ __('receiving.file.error') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($rows as $row)
                <tr class="border-t border-gray-200 dark:border-white/10">
                    <td class="py-1 pr-2">{{ $row['row'] }}</td>
                    <td class="py-1 px-2">{{ $row['sku'] }}</td>
                    <td class="py-1 px-2">{{ $row['name'] ?? '—' }}</td>
                    <td class="py-1 px-2 text-right">{{ $row['qty'] ?? $row['qty_text'] }}</td>
                    <td class="py-1 px-2 text-right">{{ $row['price'] ?? $row['price_text'] }}</td>
                    <td class="py-1 px-2 text-danger-600 dark:text-danger-400">{{ $row['error'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
