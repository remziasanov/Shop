@extends('storefront.layouts.app')

@section('content')
    <div class="mx-auto w-full max-w-3xl py-6">
        <p class="text-sm"><a href="{{ route('account') }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('account.index.title') }}</a></p>
        <h1 class="mt-2 text-2xl font-bold md:text-3xl">{{ __('b2b.cabinet.title') }}</h1>
        <p class="mt-1 text-sm text-ink-mid" data-contract-term>{{ $until === null ? __('b2b.cabinet.no_term') : __('b2b.cabinet.until', ['date' => $until]) }}</p>

        @if ($rows->total() === 0)
            <p class="mt-6 text-ink-mid">{{ __('b2b.cabinet.empty') }}</p>
        @else
            <p class="mt-4"><a href="{{ route('customer.contract-prices.download') }}" class="inline-flex min-h-11 items-center rounded-btn border border-primary px-4 py-2 text-sm font-medium text-primary hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-contract-download>{{ __('b2b.cabinet.download') }}</a></p>

            <ul class="mt-4 divide-y divide-line" data-contract-rows>
                @foreach ($rows as $row)
                    <li class="flex items-baseline justify-between gap-3 py-3">
                        <span class="min-w-0 flex-1 break-words">
                            <span class="block font-medium">{{ $names[$row->id] }}</span>
                            <span class="block text-sm text-muted">{{ $row->variant->sku ?? $row->product->sku }}@if ($row->min_qty > 1) · {{ __('b2b.cabinet.from_qty', ['qty' => $row->min_qty]) }}@endif</span>
                        </span>
                        <span class="whitespace-nowrap font-semibold">{{ \App\Support\Money::format(\App\Support\Money::fromRubles($row->price)) }}</span>
                    </li>
                @endforeach
            </ul>
            <div class="mt-4">{{ $rows->links('storefront.partials.pagination') }}</div>
        @endif
    </div>
@endsection
