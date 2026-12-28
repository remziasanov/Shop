@extends('storefront.layouts.app')

@section('content')
    <div class="mx-auto w-full max-w-2xl py-6">
        <p class="text-sm"><a href="{{ route('account') }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('account.index.title') }}</a></p>
        <div class="mt-2 flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-bold md:text-3xl">{{ __('account.notifications.title') }}</h1>
            @if ($unreadTotal > 0)
                <form method="POST" action="{{ route('customer.notifications.read-all') }}">
                    @csrf
                    <x-account.button variant="secondary" class="text-sm">{{ __('account.notifications.read_all') }}</x-account.button>
                </form>
            @endif
        </div>
        <p class="mt-1 text-sm text-ink-mid">{{ __('account.notifications.retention', ['days' => \App\Models\CustomerNotification::RETENTION_DAYS]) }}</p>
        <div class="mt-4">
            <x-account.errors />
        </div>

        {{-- TG-07, TG-11: Telegram as a third channel next to e-mail and the cabinet. --}}
        @if ($telegram['available'] || $telegram['linked'])
            <section class="mt-4 rounded-card border border-line p-4" aria-labelledby="account-telegram" data-telegram-block>
                <h2 id="account-telegram" class="font-body font-semibold">{{ __('telegram.cabinet.title') }}</h2>
                @if ($telegram['linked'])
                    <p class="mt-1 text-sm text-ink-mid" data-telegram-linked>{{ __('telegram.cabinet.connected') }}@if ($telegram['username']) ({{ '@'.$telegram['username'] }})@endif</p>
                    @if ($telegram['needsStart'])
                        <p class="mt-1 text-sm text-ink-soft" data-telegram-start-hint>{{ __('telegram.cabinet.start_hint') }}</p>
                    @endif
                    @if ($telegram['stopped'])
                        <p class="mt-1 text-sm text-ink-soft" data-telegram-stopped>{{ __('telegram_notify.cabinet.stopped') }}</p>
                    @endif
                    {{-- TN-05: which events come to Telegram; the checked ones stay on. --}}
                    @if ($telegram['events'] !== [])
                        <form method="POST" action="{{ route('customer.telegram.events') }}" class="mt-3" data-telegram-events>
                            @csrf
                            <fieldset>
                                <legend class="text-sm font-medium">{{ __('telegram_notify.cabinet.events_title') }}</legend>
                                <div class="mt-2 space-y-1">
                                    @foreach ($telegram['events'] as $event)
                                        <label class="flex min-h-11 items-center gap-3 text-sm">
                                            <input type="checkbox" name="events[]" value="{{ $event['value'] }}" @checked($event['enabled']) class="size-5 rounded border-line text-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                                            <span>{{ $event['label'] }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </fieldset>
                            <x-account.button variant="secondary" class="mt-2 text-sm">{{ __('telegram_notify.cabinet.save') }}</x-account.button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('customer.telegram.disconnect') }}" class="mt-3">
                        @csrf
                        <x-account.button variant="secondary" class="text-sm">{{ __('telegram.cabinet.disconnect') }}</x-account.button>
                    </form>
                @else
                    <p class="mt-1 text-sm text-ink-mid">{{ __('telegram.cabinet.text') }}</p>
                    <form method="POST" action="{{ route('customer.telegram.connect') }}" class="mt-3">
                        @csrf
                        <x-account.button class="text-sm">{{ __('telegram.cabinet.connect') }}</x-account.button>
                    </form>
                @endif
            </section>
        @endif

        {{-- SB-06: consent to advertising, each channel on its own. --}}
        @if ($marketing !== null)
            <section class="mt-4 rounded-card border border-line p-4" aria-labelledby="account-marketing" data-marketing-block>
                <h2 id="account-marketing" class="font-body font-semibold">{{ __('consent.cabinet.title') }}</h2>
                <p class="mt-1 text-sm text-ink-mid">
                    {{ $marketing['consent']['text'] }}
                    @if ($marketing['consent']['url'])
                        <a href="{{ $marketing['consent']['url'] }}" target="_blank" rel="noopener" class="text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('storefront_sales.checkout.consent_link') }}<span class="sr-only">{{ __('a11y.new_tab') }}</span></a>
                    @endif
                </p>
                <ul class="mt-2 divide-y divide-line">
                    @foreach (['email', 'telegram'] as $channel)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-2" data-marketing-channel="{{ $channel }}">
                            <div>
                                <p class="text-sm font-medium">{{ __('consent.cabinet.'.$channel) }}</p>
                                @if ($marketing[$channel] !== null)
                                    <p class="text-xs text-muted">{{ __('consent.cabinet.given', ['date' => $marketing[$channel]]) }}</p>
                                @endif
                                @if ($channel === 'telegram' && ! $marketing['linked'])
                                    <p class="text-xs text-muted">{{ __('consent.cabinet.telegram_hint') }}</p>
                                @endif
                            </div>
                            <form method="POST" action="{{ route('customer.marketing.update') }}">
                                @csrf
                                <input type="hidden" name="channel" value="{{ $channel }}">
                                <input type="hidden" name="enabled" value="{{ $marketing[$channel] === null ? 1 : 0 }}">
                                <x-account.button variant="secondary" class="min-h-11 text-sm" role="switch" :aria-checked="$marketing[$channel] === null ? 'false' : 'true'">
                                    {{ __($marketing[$channel] === null ? 'consent.cabinet.enable' : 'consent.cabinet.disable') }}<span class="sr-only">: {{ __('consent.cabinet.'.$channel) }}</span>
                                </x-account.button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        {{-- BS-09: «Жду поступления». --}}
        @if ($waiting !== [])
            <section class="mt-4 rounded-card border border-line p-4" aria-labelledby="account-waiting" data-waiting>
                <h2 id="account-waiting" class="font-body font-semibold">{{ __('back_in_stock.account.title') }}</h2>
                <ul class="mt-2 divide-y divide-line">
                    @foreach ($waiting as $row)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-3" data-waiting-row>
                            <div class="min-w-0">
                                @if ($row['url'] !== null)
                                    <a href="{{ $row['url'] }}" class="break-words font-medium text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ $row['name'] }}</a>
                                @else
                                    <p class="break-words font-medium">{{ $row['name'] }}</p>
                                    <p class="text-sm text-muted">{{ __('back_in_stock.account.hidden') }}</p>
                                @endif
                                @if ($row['variant'] !== null)
                                    <p class="text-sm text-ink-soft">{{ $row['variant'] }}</p>
                                @endif
                                <p class="mt-1 text-xs text-muted">{{ __('back_in_stock.account.requested', ['date' => $row['date']]) }} · {{ __('back_in_stock.account.channel', ['channel' => $row['channel']]) }}</p>
                            </div>
                            <form method="POST" action="{{ route('customer.back-in-stock.cancel', $row['id']) }}">
                                @csrf
                                <x-account.button variant="secondary" class="text-sm">{{ __('back_in_stock.account.cancel') }}<span class="sr-only">: {{ $row['name'] }}</span></x-account.button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($notifications->isEmpty())
            <p class="rounded-card border border-line p-4 text-ink-mid" data-notifications-empty>{{ __('account.notifications.empty') }}</p>
        @else
            <ul class="space-y-3 md:space-y-0 md:divide-y md:divide-line md:rounded-card md:border md:border-line">
                @foreach ($notifications as $notification)
                    <li class="p-4 max-md:rounded-card max-md:border max-md:border-line {{ $notification->read_at === null ? 'bg-surface-2' : '' }}" data-notification @if ($notification->read_at === null) data-unread @endif>
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p class="{{ $notification->read_at === null ? 'font-semibold' : 'font-medium' }}">{{ $notification->title }}</p>
                                <p class="text-sm text-ink-soft">{{ $notification->body }}</p>
                                <p class="mt-1 text-xs text-muted">{{ $notification->created_at?->format('d.m.Y H:i') }}</p>
                            </div>
                            <form method="POST" action="{{ route('customer.notifications.read', $notification->id) }}">
                                @csrf
                                <x-account.button variant="secondary" class="text-sm">
                                    {{ $notification->url ? __('account.notifications.open') : __('account.notifications.mark_read') }}
                                </x-account.button>
                            </form>
                        </div>
                    </li>
                @endforeach
            </ul>
            {{ $notifications->links('storefront.partials.pagination') }}
        @endif
    </div>
@endsection
