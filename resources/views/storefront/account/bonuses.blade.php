@extends('storefront.layouts.app')

@section('content')
    <div class="mx-auto w-full max-w-3xl py-6">
        <p class="text-sm"><a href="{{ route('account') }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('account.index.title') }}</a></p>
        <h1 class="mt-2 text-2xl font-bold md:text-3xl">{{ __('loyalty.cabinet.title') }}</h1>
        <div class="mt-4"><x-account.errors /></div>

        <section class="rounded-card border border-line p-4" data-points-summary>
            <p class="text-lg font-bold" data-points-balance>{{ __('loyalty.cabinet.available', ['count' => $summary['balance']]) }}</p>
            @if ($summary['pending'] > 0)
                <p class="mt-1 text-sm text-ink-mid" data-points-pending>{{ $dates['pending_at'] === null ? __('loyalty.cabinet.pending', ['count' => $summary['pending']]) : __('loyalty.cabinet.pending_from', ['count' => $summary['pending'], 'date' => $dates['pending_at']->format('d.m.Y')]) }}</p>
            @endif
            @if ($dates['expires'] > 0)
                <p class="mt-1 text-sm text-ink-mid" data-points-expiring>{{ trans_choice('loyalty.cabinet.expiring', $dates['expires'], ['count' => $dates['expires'], 'date' => $dates['expires_at']?->format('d.m.Y')]) }}</p>
            @endif
            @if ($summary['debt'] > 0)
                <p class="mt-2 rounded-btn border border-warn-line bg-warn-wash p-2 text-sm text-warn-ink" data-points-debt>{{ trans_choice('loyalty.cabinet.debt', $summary['debt'], ['count' => $summary['debt']]) }}</p>
            @endif
        </section>

        <section class="mt-4 rounded-card border border-line p-4 text-sm" data-points-rules>
            <p>{{ __('loyalty.cabinet.rules', ['percent' => str_replace('.', ',', rtrim(rtrim($settings->points_accrual_percent, '0'), '.')), 'limit' => $settings->points_spend_limit_percent]) }}
                @if ($settings->points_expiry_days > 0) {{ trans_choice('loyalty.cabinet.lifetime', $settings->points_expiry_days, ['count' => $settings->points_expiry_days]) }} @endif
            </p>
            @if (trim($settings->points_terms) !== '')
                <p class="mt-2 whitespace-pre-line text-ink-mid">{{ $settings->points_terms }}</p>
            @endif
        </section>

<?php if (($referral ?? null) !== null): ?>
        @include('storefront.account.partials.referral', ['referral' => $referral, 'settings' => $settings])
<?php endif; ?>

        <section class="mt-6" aria-labelledby="points-history">
            <h2 id="points-history" class="text-lg font-semibold">{{ __('loyalty.cabinet.history') }}</h2>
            @if ($history->isEmpty())
                <p class="mt-2 text-sm text-ink-mid">{{ __('loyalty.cabinet.empty') }}</p>
            @else
                <ul class="mt-2 divide-y divide-line text-sm" data-points-history>
                    @foreach ($history as $row)
                        <li class="flex flex-wrap justify-between gap-2 py-2">
                            <span>
                                {{ $row->created_at->format('d.m.Y') }} · {{ $row->kind->label() }}
                                @if ($row->getAttribute('order_uuid') !== null)
                                    · <a href="{{ route('customer.orders.show', $row->getAttribute('order_uuid')) }}" class="text-primary underline">{{ $row->getAttribute('order_number') }}</a>
                                @endif
                                @if ($row->points > 0 && $row->getAttribute('lot_available_at') !== null)
                                    <span class="block text-xs text-muted">{{ __('loyalty.cabinet.from', ['date' => \Illuminate\Support\Carbon::parse($row->getAttribute('lot_available_at'))->format('d.m.Y')]) }}@if ($row->getAttribute('lot_expires_at') !== null), {{ __('loyalty.cabinet.until', ['date' => \Illuminate\Support\Carbon::parse($row->getAttribute('lot_expires_at'))->format('d.m.Y')]) }}@endif</span>
                                @endif
                            </span>
                            <span class="font-medium">{{ $row->points > 0 ? '+' : ($row->points < 0 ? '−' : '') }}{{ abs($row->points) }}</span>
                        </li>
                    @endforeach
                </ul>
                <div class="mt-4">{{ $history->links('storefront.partials.pagination') }}</div>
            @endif
        </section>

        <form method="POST" action="{{ route('customer.bonuses.notices') }}" class="mt-6 space-y-3 rounded-card border border-line p-4">
            @csrf
            <label class="flex min-h-11 cursor-pointer items-center gap-3 text-sm">
                <input type="checkbox" name="loyalty_notices" value="1" @checked($notices) class="h-4 w-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                <span>{{ __('loyalty.cabinet.notices') }}</span>
            </label>
            <x-account.button variant="secondary">{{ __('loyalty.cabinet.save') }}</x-account.button>
        </form>
    </div>
@endsection
