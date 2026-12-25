@php
    use App\Services\Returns\ReturnPresenter;
@endphp
<div style="overflow-x: auto">
    <style>
        .rt { width: 100%; border-collapse: collapse; font-size: .875rem; }
        .rt th, .rt td { padding: .5rem .75rem; text-align: start; vertical-align: top; border-bottom: 1px solid rgba(128, 128, 128, .22); }
        .rt .rt-num { text-align: end; white-space: nowrap; }
    </style>
    <table class="rt">
        <thead>
        <tr>
            <th>{{ __('returns.preview.position') }}</th>
            <th class="rt-num">{{ __('returns.fields.qty') }}</th>
            <th>{{ __('returns.fields.disposition') }}</th>
            <th class="rt-num">{{ __('returns.fields.restocked') }}</th>
            <th class="rt-num">{{ __('returns.fields.amount') }}</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($items as $item)
            <tr>
                <td>{{ $item->orderItem?->sku }} — {{ $item->orderItem?->displayName() }}</td>
                <td class="rt-num">{{ $item->qty }}</td>
                <td>{{ $item->disposition->label() }}</td>
                <td class="rt-num">{{ $item->restocked_qty }}</td>
                <td class="rt-num">{{ ReturnPresenter::money($item->amount) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
