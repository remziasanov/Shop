@extends('storefront.layouts.app')

@section('content')
    <div class="mx-auto w-full max-w-3xl py-6">
        <h1 class="text-2xl font-bold md:text-3xl">{{ __('account.index.title') }}</h1>
        <div class="mt-4">
            <x-account.errors />
        </div>

        @if ($phonePrompt)
            {{-- PV-07, PV-13 а: «обязательно» — requests wait for the verified phone; «можно позже» — only an offer. --}}
            <div class="mt-4 rounded-card border border-primary p-4" data-phone-prompt>
                <p class="font-semibold">{{ __('phone_verification.screen.prompt_title') }}</p>
                <p class="mt-1 text-sm text-ink-mid">{{ __($phoneLocked ? 'phone_verification.screen.prompt_required' : 'phone_verification.screen.prompt_later') }}</p>
                <a href="{{ route('customer.phone') }}" class="mt-3 inline-flex min-h-11 items-center rounded-btn bg-primary px-5 py-2 font-medium text-on-primary hover:opacity-90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">{{ __('phone_verification.screen.prompt_action') }}</a>
            </div>
        @endif

        <dl class="mt-2 grid gap-x-8 gap-y-2 text-sm sm:grid-cols-[max-content_1fr]">
            <dt class="text-muted">{{ __('account.fields.name') }}</dt>
            <dd class="font-medium">{{ $customer->name }}</dd>
            <dt class="text-muted">{{ __('account.fields.email') }}</dt>
            <dd class="font-medium">{{ $customer->email }}</dd>
            @if ($customer->phone)
                <dt class="text-muted">{{ __('account.fields.phone') }}</dt>
                <dd class="font-medium">{{ $customer->phone }}@if ($customer->phone_verified_at) <span class="ml-2 text-sm font-normal text-success-ink" data-phone-verified>{{ __('phone_verification.screen.verified') }}</span>@endif</dd>
            @endif
            <dt class="text-muted">{{ __('account.index.group') }}</dt>
            <dd class="font-medium">{{ $groupName }}</dd>
        </dl>

        {{-- MB-22: «Установить приложение» (Android / desktop), hidden unless the browser offers the install. --}}
        <div class="mt-4">@include('storefront.partials.install-button', ['class' => 'inline-flex min-h-11 items-center gap-2 rounded-btn border border-primary px-4 py-2 text-sm font-medium text-primary hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary'])</div>

        {{-- Sections of the cabinet. Wholesale access (stage 9, part B) adds its link below the security section. --}}
        <nav class="mt-8" aria-label="{{ __('account.index.sections') }}">
            <ul class="grid gap-3 sm:grid-cols-2">
                <li>
                    <a href="{{ route('customer.profile') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                        <span class="block font-semibold">{{ __('account.profile.title') }}</span>
                        <span class="block text-sm text-ink-mid">{{ __('account.index.profile_hint') }}</span>
                    </a>
                </li>
<?php if ($quickOrderLink ?? false) { ?>
                    <li>
                        <a href="{{ route('quick-order') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-quick-order-link>
                            <span class="block font-semibold">{{ __('b2b.quick.title') }}</span>
                            <span class="block text-sm text-ink-mid">{{ __('b2b.quick.menu_hint') }}</span>
                        </a>
                    </li>
<?php } ?>
                <li>
                    <a href="{{ route('customer.orders') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                        <span class="block font-semibold">{{ __('account.orders.title') }}</span>
                        <span class="block text-sm text-ink-mid">{{ __('account.index.orders_hint') }}</span>
                    </a>
                </li>
<?php if ($hasCredit ?? false) { ?>
                    <li>
                        <a href="{{ route('customer.credit') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-credit-link>
                            <span class="block font-semibold">{{ __('b2b.credit.title') }}</span>
                            <span class="block text-sm text-ink-mid">{{ __('b2b.credit.menu_hint') }}</span>
                        </a>
                    </li>
<?php } ?>
<?php if ($contractList !== null) { ?>
                    <li>
                        <a href="{{ route('customer.contract-prices') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-contract-prices-link>
                            <span class="block font-semibold">{{ __('b2b.cabinet.title') }}</span>
                            <span class="block text-sm text-ink-mid">{{ $contractList->valid_until === null ? __('b2b.cabinet.no_term') : __('b2b.cabinet.until', ['date' => $contractList->valid_until->format('d.m.Y')]) }}</span>
                        </a>
                    </li>
<?php } ?>
<?php if (($points ?? null) !== null) { ?>
                <li>
                    <a href="{{ route('customer.bonuses') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-bonuses-link>
                        <span class="block font-semibold">{{ __('loyalty.cabinet.menu', ['count' => $points['balance']]) }}</span>
                        <span class="block text-sm text-ink-mid">{{ __('loyalty.cabinet.menu_hint') }}</span>
                    </a>
                </li>
<?php } ?>
<?php if ($referral ?? false) { ?>
                <li>
                    <a href="{{ route('customer.bonuses') }}#referral" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-referral-link>
                        <span class="block font-semibold">{{ __('loyalty.referral.tile') }}</span>
                        <span class="block text-sm text-ink-mid">{{ __('loyalty.referral.tile_hint') }}</span>
                    </a>
                </li>
<?php } ?>
<?php if ($hasCertificates) { ?>
                <li>
                    <a href="{{ route('customer.certificates') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-certificates-link>
                        <span class="block font-semibold">{{ __('certificates.cabinet.title') }}</span>
                        <span class="block text-sm text-ink-mid">{{ __('certificates.cabinet.menu_hint') }}</span>
                    </a>
                </li>
<?php } ?>
                @if ($wishlistEnabled ?? false)
                    <li>
                        <a href="{{ route('favorites') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-wl-cabinet>
                            <span class="block font-semibold">{{ __('wishlist.title') }}</span>
                            <span class="block text-sm text-ink-mid">{{ __('wishlist.menu_hint') }}</span>
                        </a>
                    </li>
                @endif
                @if (app(\App\Settings\ReviewSettings::class)->enabled)
                    <li>
                        <a href="{{ route('customer.reviews') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-reviews-link>
                            <span class="block font-semibold">{{ __('reviews.cabinet.title') }}</span>
                            <span class="block text-sm text-ink-mid">{{ __('reviews.cabinet.menu_hint') }}</span>
                        </a>
                    </li>
                @endif
                <li>
                    <a href="{{ route('customer.addresses') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                        <span class="block font-semibold">{{ __('account.addresses.title') }}</span>
                        <span class="block text-sm text-ink-mid">{{ __('account.index.addresses_hint') }}</span>
                    </a>
                </li>
                <li>
                    <a href="{{ route('customer.company') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                        <span class="block font-semibold">{{ __($companiesOn ? 'b2b.companies.title' : 'account.company.title') }}</span>
                        <span class="block text-sm text-ink-mid">{{ __($companiesOn ? 'b2b.companies.menu_hint' : 'account.index.company_hint') }}</span>
                    </a>
                </li>
                <li>
                    <a href="{{ route('customer.notifications') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                        <span class="block font-semibold">{{ __('account.notifications.title') }} @if ($unreadCount > 0)<span class="ml-1 rounded-full bg-primary px-2 py-0.5 text-xs font-medium text-on-primary" data-unread-count>{{ $unreadCount }}</span>@endif</span>
                        <span class="block text-sm text-ink-mid">{{ __('account.index.notifications_hint') }}</span>
                    </a>
                </li>
                <li>
                    <a href="{{ route('customer.exports') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-exports-link>
                        <span class="block font-semibold">{{ __('customer_export.list.title') }}</span>
                        <span class="block text-sm text-ink-mid">{{ __('customer_export.list.index_hint') }}</span>
                    </a>
                </li>
                @if (app(\App\Services\Access\ViewerContext::class)->access()->allowsSection(\App\Enums\StorefrontSection::PriceList))
                    {{-- CG-17: the wholesale price list of the customer's group. --}}
                    <li>
                        <a href="{{ route('customer.price-list') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-price-list-link>
                            <span class="block font-semibold">{{ __('group_prices.price_list.title') }}</span>
                            <span class="block text-sm text-ink-mid">{{ __('group_prices.price_list.download') }}</span>
                        </a>
                    </li>
                @endif
                <li>
                    <a href="{{ route('customer.security') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                        <span class="block font-semibold">{{ __('account.security.title') }}</span>
                        <span class="block text-sm text-ink-mid">{{ __('account.index.security_hint') }}</span>
                    </a>
                </li>
                <li>
                    <a href="{{ route('customer.wholesale') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                        <span class="block font-semibold">{{ __('wholesale.page.title') }}</span>
                        <span class="block text-sm text-ink-mid">{{ __('wholesale.page.menu_hint') }}</span>
                    </a>
                </li>
            </ul>
        </nav>

        @if (\App\Support\TelegramMode::active())
            {{-- TM-06, TM-09: the Mini App cabinet also leads to the shop details and to the site in the browser. --}}
            <ul class="mt-6 grid gap-3 sm:grid-cols-2">
                <li>
                    <a href="{{ route('tg.about') }}" class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-tg-about>
                        <span class="block font-semibold">{{ __('telegram_miniapp.account.about') }}</span>
                        <span class="block text-sm text-ink-mid">{{ __('telegram_miniapp.about.hint') }}</span>
                    </a>
                </li>
                <li>
                    <a href="{{ route('home') }}" target="_blank" rel="noopener" data-tg-browser class="block rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-tg-open-site>
                        <span class="block font-semibold">{{ __('telegram_miniapp.account.open_site') }}</span>
                    <span class="sr-only">{{ __('a11y.new_tab') }}</span></a>
                </li>
            </ul>
@if ($cookieSettingsUrl ?? null)
            {{-- CK-07: the Mini App has no footer. --}}
            <a href="{{ $cookieSettingsUrl }}" class="mt-3 block rounded-card border border-line p-4 font-semibold hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-cookie-settings-link>{{ __('cookies.link') }}</a>
@endif
        @endif

        <form method="POST" action="{{ route('customer.logout') }}" class="mt-8"
              @if (\App\Support\TelegramMode::active()) onsubmit="return confirm(@js(__('telegram_miniapp.account.logout_confirm')))" @endif>
            @csrf
            @if (\App\Support\TelegramMode::active())
                <p class="mb-3 text-sm text-ink-mid" data-tg-logout-warning>{{ __('telegram_miniapp.account.logout_warning') }}</p>
            @endif
            <x-account.button variant="secondary">{{ __('account.actions.logout') }}</x-account.button>
        </form>
    </div>
@endsection
