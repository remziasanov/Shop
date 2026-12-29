@extends('storefront.layouts.app')

{{-- AN-10: the links of the table hold the UUIDs of requests. --}}
@push('head')
    <meta name="referrer" content="no-referrer">
@endpush

@section('content')
    <div class="mx-auto w-full max-w-3xl py-6">
        <p class="text-sm"><a href="{{ route('account') }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('account.index.title') }}</a></p>
        <h1 class="mt-2 text-2xl font-bold md:text-3xl">{{ __('b2b.credit.title') }}</h1>
<?php if ($company !== null) { ?>
        <p class="mt-1 text-sm text-ink-mid" data-credit-company>{{ __('b2b.credit.company', ['name' => $company]) }}</p>
<?php } ?>
<?php if ($inactive) { ?>
        <p class="mt-2 text-sm font-semibold" data-credit-inactive>{{ __('b2b.credit.inactive') }}</p>
<?php } ?>

        <dl class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4" data-credit-figures>
            <div class="rounded-card border border-line p-3">
                <dt class="text-sm text-muted">{{ __('b2b.credit.limit') }}</dt>
                <dd class="font-semibold" data-credit-limit>{{ \App\Support\Money::format($limit) }}</dd>
            </div>
            <div class="rounded-card border border-line p-3">
                <dt class="text-sm text-muted">{{ __('b2b.credit.used') }}</dt>
                <dd class="font-semibold" data-credit-used>{{ \App\Support\Money::format($figures->debt) }}</dd>
            </div>
            <div class="rounded-card border border-line p-3">
                <dt class="text-sm text-muted">{{ __('b2b.credit.available') }}</dt>
                <dd class="font-semibold" data-credit-available>{{ \App\Support\Money::format($available) }}</dd>
            </div>
            <div class="rounded-card border border-line p-3">
                <dt class="text-sm text-muted">{{ __('b2b.credit.overdue') }}</dt>
                <dd class="font-semibold @if ($figures->overdue > 0) text-danger @endif" data-credit-overdue>{{ \App\Support\Money::format($figures->overdue) }}</dd>
            </div>
        </dl>
        <p class="mt-2 text-sm text-ink-mid">{{ __('b2b.credit.term_label') }}: {{ trans_choice('b2b.credit.term_days', $term, ['days' => $term]) }}</p>

        <h2 class="mt-6 text-lg font-semibold">{{ __('b2b.credit.orders') }}</h2>
        @if ($orders->total() === 0)
            <p class="mt-2 text-ink-mid">{{ __('b2b.credit.empty') }}</p>
        @else
            <ul class="mt-2 divide-y divide-line rounded-card border border-line" data-credit-orders>
                @foreach ($orders as $order)
                    @php($summary = \App\Services\Orders\PaymentSummary::of($order))
                    <li class="space-y-1 p-3 text-sm" data-credit-order>
                        <p class="flex flex-wrap items-baseline justify-between gap-2">
                            <a href="{{ route('customer.orders.show', $order->uuid) }}" class="inline-flex min-h-11 items-center font-medium text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('b2b.credit.order_number') }} {{ $order->number }}</a>
                            <span class="font-semibold">{{ __('payments.remaining', ['amount' => \App\Support\Money::format($summary->remaining())]) }}</span>
                        </p>
                        <p class="text-ink-mid">{{ __('b2b.credit.order_total') }}: {{ \App\Support\Money::format($summary->total) }} · {{ __('b2b.credit.order_paid') }}: {{ \App\Support\Money::format($summary->paid) }}</p>
                        <p>
                            @if ($order->payment_due_at === null)
                                {{ __('b2b.credit.due') }}: {{ __('b2b.credit.due_after_completion') }}
                            @else
                                {{ __('b2b.credit.due_line', ['date' => $order->payment_due_at->format('d.m.Y')]) }}
                                @if ($order->payment_due_at->toDateString() < $today)
                                    <span class="font-semibold text-danger" data-credit-late>{{ __('b2b.credit.overdue_mark') }}</span>
                                @endif
                            @endif
                        </p>
<?php if ($invoices[$order->id] ?? false) { ?>
                        <p><a href="{{ route('customer.orders.blank', $order->uuid) }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-credit-invoice>{{ __('b2b.credit.invoice') }}</a></p>
<?php } ?>
                    </li>
                @endforeach
            </ul>
            <div class="mt-4">{{ $orders->links('storefront.partials.pagination') }}</div>
        @endif
    </div>
@endsection
