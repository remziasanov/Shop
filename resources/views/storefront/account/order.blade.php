@extends('storefront.layouts.app')

{{-- AN-10: the address holds the UUID of the request; the next page must not see it as its referrer. --}}
@push('head')
    <meta name="referrer" content="no-referrer">
@endpush

@section('content')
    <div class="mx-auto w-full max-w-3xl py-6">
        <p class="text-sm"><a href="{{ route('customer.orders') }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('account.orders.title') }}</a></p>
        <h1 class="mt-2 text-2xl font-bold md:text-3xl">{{ $order->type->label() }} {{ $order->number }}</h1>
        <p class="mt-1 text-sm text-ink-mid">{{ __('account.orders.created', ['date' => $order->created_at?->format('d.m.Y H:i')]) }}</p>
        <div class="mt-4">
            <x-account.errors />
        </div>

        <dl class="grid gap-x-8 gap-y-2 text-sm sm:grid-cols-[max-content_1fr]">
            <dt class="text-muted">{{ __('account.orders.status') }}</dt>
            <dd class="font-medium" data-order-status>{{ $order->status->label($order->type) }}</dd>
            @if ($order->customer_group_name)
                <dt class="text-muted">{{ __('account.orders.group') }}</dt>
                <dd class="font-medium" data-order-group>{{ $order->customer_group_name }}</dd>
            @endif
<?php if ($company !== null) { ?>
            <dt class="text-muted">{{ __('b2b.companies.order.company') }}</dt>
            <dd class="break-words font-medium" data-order-company>{{ $company }}</dd>
<?php } ?>
<?php if ($author !== null) { ?>
            <dt class="text-muted">{{ __('b2b.companies.order.author') }}</dt>
            <dd class="font-medium" data-order-author>{{ $author }}</dd>
<?php } ?>
            @if ($order->type === \App\Enums\OrderType::Reservation && $order->reserved_until)
                <dt class="text-muted">{{ __('account.orders.reserved_until') }}</dt>
                <dd class="font-medium" data-reserved-until>{{ $order->reserved_until->format('d.m.Y H:i') }}</dd>
            @endif
            @if ($order->delivery_method)
                <dt class="text-muted">{{ __('account.orders.delivery') }}</dt>
                <dd class="font-medium">{{ $order->delivery_method }}</dd>
            @endif
            @if ($order->delivery_address)
                <dt class="text-muted">{{ __('account.orders.address') }}</dt>
                <dd class="font-medium">{{ $order->delivery_address }}</dd>
            @endif
            @if ($order->payment_method)
                <dt class="text-muted">{{ __('account.orders.payment') }}</dt>
                <dd class="font-medium">{{ $order->payment_method }}</dd>
            @endif
<?php if (($creditDue ?? null) !== null) { ?>
            <dt class="text-muted">{{ __('b2b.credit.due') }}</dt>
            <dd class="font-medium" data-credit-due>{{ $creditDue->format('d.m.Y') }}@if ($creditDue->toDateString() < \App\Services\Pricing\ContractPrices::today()) <span class="text-danger">{{ __('b2b.credit.overdue_mark') }}</span>@endif</dd>
<?php } ?>
        </dl>

        @if ($payment !== null)
            {{-- PS-08: figures only; operations, authors and comments are never shown. --}}
            <section class="mt-6 rounded-card border border-line p-4" aria-labelledby="order-payment" data-order-payment>
                <h2 id="order-payment" class="text-lg font-semibold">{{ __('payments.title') }}</h2>
                @if ($payment->notRequired())
                    <p class="mt-2 text-sm">{{ __('payments.not_required') }}</p>
                @else
                    <p class="mt-2"><x-account.payment-badge :status="$payment->status" /></p>
<?php if ($payment->certificate === 0 || $payment->total > 0) { ?>
                    <p class="mt-2 text-sm">{{ __('payments.paid_of', ['paid' => \App\Support\Money::format($payment->paid), 'total' => \App\Support\Money::format($payment->total)]) }}</p>
<?php } ?>
                    @if ($payment->remaining() > 0)
                        <p class="text-sm text-ink-mid">{{ __('payments.remaining', ['amount' => \App\Support\Money::format($payment->remaining())]) }}</p>
                    @endif
                @endif
            </section>
        @endif

        @if ($returns->isNotEmpty())
            {{-- RT-20: numbers, dates, positions and amounts only. --}}
            <section class="mt-6 rounded-card border border-line p-4" aria-labelledby="order-returns" data-order-returns>
                <h2 id="order-returns" class="text-lg font-semibold">{{ __('returns.cabinet.block') }}</h2>
                <ul class="mt-2 divide-y divide-line text-sm">
                    @foreach ($returns as $return)
                        <li class="py-2" data-order-return>
                            <p class="font-medium">{{ __('returns.cabinet.title', ['number' => $return->number, 'date' => (string) $return->posted_at?->format('d.m.Y')]) }}</p>
                            <ul class="mt-1">
                                @foreach ($return->items as $line)
                                    <li class="break-words">{{ $line->titleText() }} × {{ $line->qty }}</li>
                                @endforeach
                            </ul>
                            <p class="mt-1">{{ __('returns.cabinet.amount', ['amount' => \App\Services\Returns\ReturnPresenter::money($return->refund_amount)]) }}</p>
<?php foreach (\App\Services\Returns\ReturnPresenter::tenderLines($order, $return) as $splitLine) { ?>
                            <p class="text-ink-mid" data-return-split>{{ $splitLine }}</p>
<?php } ?>
                            @if ($showRefundState && $return->activeRefund() !== null)
                                <p class="text-ink-mid" data-return-refunded>{{ __('returns.cabinet.refunded') }}</p>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($tracking !== null)
            <section class="mt-6 rounded-card border border-line p-4" aria-labelledby="order-tracking" data-order-tracking>
                <h2 id="order-tracking" class="text-lg font-semibold">{{ __('order_desk.tracking.block') }}</h2>
                <dl class="mt-2 grid gap-x-8 gap-y-2 text-sm sm:grid-cols-[max-content_1fr]">
                    <dt class="text-muted">{{ __('order_desk.tracking.carrier') }}</dt>
                    <dd class="font-medium">{{ $tracking['carrier'] }}</dd>
                    <dt class="text-muted">{{ __('order_desk.tracking.number') }}</dt>
                    <dd class="font-medium">
                        <span class="break-all">{{ $tracking['number'] }}</span>
                        <span x-data="{ copied: false }">
                            <button type="button" x-cloak class="ml-2 inline-flex min-h-11 items-center rounded-btn border border-line-strong px-3 text-sm hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                                    @click="navigator.clipboard.writeText(@js($tracking['number'])).then(() => copied = true)" data-copy-tracking>
                                <span x-text="copied ? @js(__('order_desk.tracking.copied')) : @js(__('order_desk.tracking.copy'))">{{ __('order_desk.tracking.copy') }}</span>
                            </button>
                        </span>
                    </dd>
                </dl>
                @if ($tracking['url'] !== null)
                    <p class="mt-2"><a href="{{ $tracking['url'] }}" target="_blank" rel="noopener noreferrer nofollow" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-tracking-link>{{ __('order_desk.tracking.follow') }}<span class="sr-only">{{ __('a11y.new_tab') }}</span></a></p>
                @endif
            </section>
        @endif

<?php if ($history !== null) { ?>
@include('storefront.partials.shipment-history')
<?php } ?>
        <section class="mt-6" aria-labelledby="order-items">
            <h2 id="order-items" class="mb-2 text-lg font-semibold">{{ __('account.orders.items') }}</h2>
            <ul class="divide-y divide-line rounded-card border border-line">
                @foreach ($order->items as $item)
                    <li class="flex flex-wrap items-baseline justify-between gap-2 p-3 text-sm">
                        <span>{{ $item->displayName() }} <span class="text-muted">× {{ $item->qty }} {{ $item->unit }}</span>{{ $item->is_bundle ? view('storefront.partials.bundle-order-lines', ['lines' => $order->partLines($item)]) : '' }}
                            @if ($item->price !== null && $item->price_source !== null)
                                {{-- CA-11: the price type of the line (GP-12 snapshot). --}}
                                <span class="block text-xs text-muted" data-price-type>{{ __('account.orders.price_type') }}: {{ $item->price_source->label() }}</span>
                            @endif
                            @include('storefront.account.partials.order-review-link', ['item' => $item])
                        </span>
                        <span class="font-medium">
                            @if ($item->price !== null)
                                {{ \App\Support\Money::format(\App\Support\Money::fromRubles($item->price)) }} → {{ \App\Support\Money::format(\App\Support\Money::fromRubles((string) $item->total)) }}
                            @else
                                {{ __('account.orders.price_on_request') }}
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
            <dl class="mt-3 space-y-1 text-sm">
                @if ($order->type === \App\Enums\OrderType::Order)
                    <div class="flex justify-between gap-3"><dt class="text-ink-mid">{{ __('account.orders.delivery_price') }}</dt><dd>{{ \App\Services\Delivery\DeliveryPriceText::for($order) }}</dd></div>
                @endif
                @foreach (\App\Support\OrderDiscountLines::for($order) as $discountLine)
                    <div class="flex justify-between gap-3 text-success-ink" data-discount-line><dt>{{ $discountLine['label'] }}</dt><dd>{{ $discountLine['value'] }}</dd></div>
                @endforeach
                <div class="flex justify-between gap-3 border-t border-line pt-2 text-lg font-semibold">
                    <dt>{{ __('account.orders.total') }}</dt>
                    <dd data-total>{{ $order->total !== null ? \App\Support\Money::format(\App\Support\Money::fromRubles($order->total)) : __('account.orders.price_on_request') }}</dd>
                </div>
<?php foreach (\App\Support\OrderTenderLines::for($order) as $tenderLine) { ?>
                <div class="flex justify-between gap-3" data-tender-line><dt>{{ $tenderLine['label'] }}</dt><dd>{{ $tenderLine['value'] }}</dd></div>
<?php } ?>
<?php if (($accruedLine ?? null) !== null) { ?>
                <div class="text-sm text-ink-mid" data-accrued>{{ $accruedLine }}</div>
<?php } ?>
            </dl>
        </section>

        {{-- Status history: the dates and statuses only; comments of the staff are internal and never shown. --}}
        <section class="mt-6" aria-labelledby="order-history">
            <h2 id="order-history" class="mb-2 text-lg font-semibold">{{ __('account.orders.history') }}</h2>
            <ol class="space-y-1 text-sm" data-status-history>
                @foreach ($order->statusHistory as $entry)
                    <li>
                        <span class="text-muted">{{ $entry->created_at->format('d.m.Y H:i') }}</span>
                        — {{ $entry->to_status->label($order->type) }}
                    </li>
                @endforeach
            </ol>
        </section>

        @if ($canDownloadBlank)
            {{-- CX-10: only for groups with the «Может скачивать бланк/счёт» flag. --}}
            <p class="mt-8">
                <a href="{{ route('customer.orders.blank', $order->uuid) }}" class="inline-block rounded-btn border border-line-strong px-4 py-2 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-order-blank>{{ __('customer_export.blank.download') }}<span class="sr-only">: {{ $order->number }}{{ __('a11y.file_pdf') }}</span></a>
            </p>
        @endif

        @if ($canRepeat)
            <form method="POST" action="{{ route('customer.orders.repeat', $order->uuid) }}" class="mt-8">
                @csrf
                <x-account.button>{{ __('account.orders.repeat') }}<span class="sr-only">: {{ $order->number }}</span></x-account.button>
            </form>
        @endif
    </div>
@endsection
