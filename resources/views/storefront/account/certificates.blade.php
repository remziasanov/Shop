@extends('storefront.layouts.app')

@section('content')
    <div class="mx-auto w-full max-w-3xl py-6">
        <p class="text-sm"><a href="{{ route('account') }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('account.index.title') }}</a></p>
        <h1 class="mt-2 text-2xl font-bold md:text-3xl">{{ __('certificates.cabinet.title') }}</h1>

        <ul class="mt-6 space-y-4">
            @foreach ($certificates as $certificate)
                <li class="rounded-card border border-line p-4" data-certificate>
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <p class="font-semibold">{{ $certificate->maskedCode() }}</p>
                        <p class="text-lg font-bold">{{ \App\Support\Money::format(\App\Support\Money::fromRubles($certificate->balance)) }}</p>
                    </div>
                    <p class="mt-1 text-sm text-ink-mid">
                        {{ $certificate->status->label() }} ·
                        {{ $certificate->expires_at === null ? __('certificates.check.no_expiry') : __('certificates.pdf.expires', ['date' => $certificate->expires_at->format('d.m.Y')]) }}
                    </p>
                    <ul class="mt-3 divide-y divide-line text-sm">
                        @foreach ($operations[$certificate->id] ?? [] as $row)
                            <li class="flex flex-wrap justify-between gap-2 py-2">
                                <span>
                                    {{ $row->created_at->format('d.m.Y') }} · {{ $row->kind->label() }}
                                    @if ($row->getAttribute('order_uuid') !== null)
                                        · <a href="{{ route('customer.orders.show', $row->getAttribute('order_uuid')) }}" class="text-primary underline">{{ $row->getAttribute('order_number') }}</a>
                                    @endif
                                </span>
                                <span class="font-medium">{{ (float) $row->amount > 0 ? '+' : ((float) $row->amount < 0 ? '−' : '') }}{{ \App\Support\Money::format(abs(\App\Support\Money::fromRubles($row->amount))) }}</span>
                            </li>
                        @endforeach
                    </ul>
                </li>
            @endforeach
        </ul>
    </div>
@endsection
