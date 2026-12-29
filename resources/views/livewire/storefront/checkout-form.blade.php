<form wire:submit="submit" class="ym-hide-content ym-disable-keys relative grid gap-6 lg:grid-cols-[1fr_22rem]" novalidate @if (\App\Support\TelegramMode::active()) data-tg-checkout @unless (session(\App\Support\TelegramMode::CHAT_KEY)) data-tg-write @endunless @endif aria-label="{{ __('storefront_sales.checkout.title') }}">
    @if ($promo['pricing']?->needsChannel)
        {{-- DS-17: a rule treats the site and the installed app differently. --}}
        <span hidden x-data x-init="if (window.shopPwa && window.shopPwa.standalone()) { $wire.set('channel', 'pwa') }"></span>
    @endif
    <div class="space-y-6">
        <x-storefront.form-error />

        @if ($hasFlexible)
            {{-- MR-04: the switch works on the «Корзина и резерв» rows; rows of other kinds go where their mode says. --}}
            <fieldset class="space-y-2 rounded-card border border-line p-4" data-checkout-choice>
                <legend class="px-1 text-lg font-semibold">{{ __('storefront_sales.checkout.choice_legend') }}</legend>
                <p class="text-sm text-ink-mid">{{ __('storefront_sales.checkout.choice_hint') }}</p>
                @foreach (['order' => 'choice_order', 'reservation' => 'choice_reservation'] as $value => $key)
                    <label class="flex cursor-pointer items-center gap-3 rounded-tile border border-line p-3 has-[:checked]:border-primary has-[:checked]:bg-surface-2">
                        <input type="radio" name="choice" value="{{ $value }}" wire:model.live="choice" class="h-4 w-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                        <span class="font-medium">{{ __('storefront_sales.checkout.'.$key) }}</span>
                    </label>
                @endforeach
            </fieldset>
        @endif

        <fieldset class="space-y-4 rounded-card border border-line p-4">
            <legend class="px-1 text-lg font-semibold">{{ __('storefront_sales.checkout.contacts') }}</legend>
            <x-storefront.field prefix="co" name="name" :label="__('storefront_sales.fields.name')" required autocomplete="name" maxlength="150" />
            <x-storefront.field prefix="co" name="phone" type="tel" :label="__('storefront_sales.fields.phone')" required autocomplete="tel" inputmode="tel"
                                :placeholder="__('storefront_sales.checkout.phone_placeholder')" x-data="phoneMask" x-on:input="format($event)" />
            @if (\App\Support\TelegramMode::active() && trim($phone) === '')
                {{-- TM-05, TG-09: the number the user shares with the bot (Telegram verifies it) fills the field. --}}
                <button type="button" data-tg-phone="co-phone" x-data="{ ok: typeof window.Telegram?.WebApp?.requestContact === 'function' }" x-show="ok" x-cloak
                        class="min-h-11 rounded-btn border border-line-strong px-4 text-sm font-medium hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('telegram_miniapp.checkout.use_my_phone') }}</button>
            @endif
            <x-storefront.field prefix="co" name="email" type="email" :label="__('storefront_sales.fields.email')" autocomplete="email" maxlength="190" />
            <x-storefront.phone-verify prefix="co-pv" :active="$pvActive" :method="$pvMethod" :can-sms="$pvCanSms" :resend-at="$pvResendAt" :phone="$pvPhone" :locked="$accountLocked" />
        </fieldset>

        @if ($hasOrder)
        {{-- MB-08: «Доставка» folds on a phone (open at first, it holds a required choice). --}}
        <div class="rounded-card border border-line p-4" x-data="{ addressSheet: false }">
        <x-storefront.collapse id="co-delivery" :title="__('storefront_sales.checkout.delivery')" :open="true" :required="true">
        <div class="space-y-3">
<?php /* Raw PHP on purpose: @if in a Livewire view adds morph comments, which would change the HTML of a shop with this off (NF-126). */ if ($quotes !== null): ?>
@include('livewire.storefront.partials.destination-fields')
@include('livewire.storefront.partials.delivery-quotes')
<?php endif; ?>
            @foreach ($quotes === null ? $deliveries : [] as $option)
                @php($method = $option['method'])
                <label class="flex cursor-pointer items-start gap-3 rounded-tile border border-line p-3 has-[:checked]:border-primary has-[:checked]:bg-surface-2">
                    <input type="radio" name="delivery" value="{{ $method->key }}" wire:model.live="delivery" class="mt-1 h-4 w-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                    <span class="flex-1">
                        <span class="block font-medium">{{ $method->name }}</span>
                        @if ($method->description)
                            <span class="block text-sm text-ink-mid">{{ $method->description }}</span>
                        @endif
                        @if ($method->freeFrom !== null && $method->price > 0)
                            <span class="block text-xs text-muted">{{ __('storefront_sales.checkout.free_from', ['amount' => \App\Support\Money::format($method->freeFrom)]) }}</span>
                        @endif
                    </span>
                    <span class="flex-none font-medium">{{ $option['price'] === 0 ? __('storefront_sales.checkout.free') : \App\Support\Money::format($option['price']) }}</span>
                </label>
            @endforeach
            @error('delivery')
                <p class="text-sm text-danger" data-field-error data-announce-change="{{ __('a11y.announce.form') }}">{{ $message }}</p>
            @enderror

            @if (count($savedAddresses) > 0)
                {{-- CA-09: saved addresses of the signed-in customer; a drop-down from 768 px, a bottom sheet on a phone (MB-08). --}}
                @php($pickedAddress = collect($savedAddresses)->firstWhere('id', $addressId))
                <div class="md:hidden" data-address-sheet-trigger>
                    <span class="mb-1 block text-sm font-medium">{{ __('account.addresses.checkout_pick') }}</span>
                    <button type="button" @click="addressSheet = true" aria-haspopup="dialog" class="flex min-h-11 w-full items-center justify-between gap-2 rounded-btn border border-line-strong px-3 py-2 text-left focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                        <span class="truncate">{{ $pickedAddress ? $pickedAddress->label : __('account.addresses.checkout_other') }}</span>
                        <svg class="h-4 w-4 flex-none" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                    </button>
                </div>
                <div class="max-md:hidden">
                    <label for="co-address-book" class="mb-1 block text-sm font-medium">{{ __('account.addresses.checkout_pick') }}</label>
                    <select id="co-address-book" wire:model.live="addressId" class="w-full rounded-btn border border-line-strong px-3 py-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-address-book>
                        <option value="">{{ __('account.addresses.checkout_other') }}</option>
                        @foreach ($savedAddresses as $saved)
                            <option value="{{ $saved->id }}">{{ $saved->label }}: {{ \Illuminate\Support\Str::limit($saved->address, 60) }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
<?php if (empty($pickup)): ?>
<?php $streetHints = app(\App\Services\Delivery\Hints\AddressHintsForm::class)->field(\App\Enums\HintPlace::Checkout, \App\Enums\HintKind::Street, 'co', true); if ($streetHints !== null): ?>
            <div x-data="addressHints(@js($streetHints))" x-on:input="onInput($event)" x-on:keydown="onKey($event)" x-on:focusout="close()">
<?php endif; ?>
            <x-storefront.field prefix="co" name="address" type="textarea" :label="__('storefront_sales.fields.address')" :required="$selectedDelivery?->requiresAddress ?? false"
                                :placeholder="__('storefront_sales.checkout.address_placeholder')" autocomplete="street-address" maxlength="500" />
<?php if ($streetHints !== null): ?>
@include('storefront.partials.hints-list', ['config' => $streetHints])
            </div>
<?php endif; ?>
<?php endif; ?>
        </div>
        </x-storefront.collapse>

        @if (count($savedAddresses) > 0)
            <x-storefront.sheet id="co-address-sheet" :title="__('mobile.checkout.address_sheet_title')" model="addressSheet">
                <ul class="divide-y divide-hairline">
                    @foreach ($savedAddresses as $saved)
                        <li>
                            <button type="button" wire:click="$set('addressId', {{ $saved->id }})" @click="addressSheet = false" aria-pressed="{{ $addressId === $saved->id ? 'true' : 'false' }}" data-address-option="{{ $saved->id }}"
                                    class="flex w-full flex-col items-start gap-0.5 px-1 py-3 text-left focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary {{ $addressId === $saved->id ? 'font-semibold text-primary' : '' }}">
                                <span>{{ $saved->label }}</span>
                                <span class="text-sm font-normal text-ink-mid">{{ \Illuminate\Support\Str::limit($saved->address, 80) }}</span>
                            </button>
                        </li>
                    @endforeach
                    <li>
                        <button type="button" wire:click="$set('addressId', null)" @click="addressSheet = false" data-address-option="other" class="flex min-h-12 w-full items-center px-1 py-3 text-left focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('mobile.checkout.address_other') }}</button>
                    </li>
                </ul>
            </x-storefront.sheet>
        @endif
        </div>

        <fieldset class="space-y-3 rounded-card border border-line p-4">
            <legend class="px-1 text-lg font-semibold">{{ __('storefront_sales.checkout.payment') }} <x-storefront.required-mark /></legend>
<?php if ($certificate['covers'] ?? false): ?>
            <p class="text-sm text-ink-mid" data-certificate-covers>{{ __('certificates.checkout.covers') }}</p>
<?php else: ?>
            @foreach ($payments as $option)
                <label class="flex cursor-pointer items-start gap-3 rounded-tile border border-line p-3 has-[:checked]:border-primary has-[:checked]:bg-surface-2">
                    <input type="radio" name="payment" value="{{ $option->key }}" wire:model="payment" class="mt-1 h-4 w-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                    <span>
                        <span class="block font-medium">{{ $option->name }}</span>
                        @if ($option->description)
                            <span class="block text-sm text-ink-mid">{{ $option->description }}</span>
                        @endif
                    </span>
                </label>
            @endforeach
<?php if (($creditReason ?? null) !== null) { ?>
            <p class="text-sm text-ink-mid" data-credit-reason>{{ $creditReason }}</p>
<?php } ?>
            @error('payment')
                <p class="text-sm text-danger" data-field-error data-announce-change="{{ __('a11y.announce.form') }}">{{ $message }}</p>
            @enderror
<?php endif; ?>
<?php if ($certificate !== null): ?>
@include('livewire.storefront.partials.certificate-box')
<?php endif; ?>
        </fieldset>

        @endif

        @if ($hasReservation)
            {{-- MR-06: one term for the whole reservation, one optional desired date; no delivery and payment. --}}
            <div class="space-y-3 rounded-card border border-line p-4" data-reservation-fields>
                <p class="text-sm text-ink-soft">{{ __('storefront_sales.checkout.reservation_text', ['date' => $reservedUntil->format('d.m.Y H:i')]) }}</p>
<?php if ($certificateReservationHint): ?>
                <p class="text-sm text-ink-mid" data-certificate-reservation-hint>{{ __('certificates.checkout.reservation_hint') }}</p>
<?php endif; ?>
                <x-storefront.field prefix="co" name="desiredDate" type="date" :label="__('storefront_sales.reservation.desired_date')" :min="now()->format('Y-m-d')" :max="$reservedUntil->format('Y-m-d')"
                                    :hint="__('storefront_sales.reservation.desired_hint', ['date' => $reservedUntil->format('d.m.Y')])" />
            </div>
        @endif

        <div class="rounded-card border border-line p-4">
            <x-storefront.collapse id="co-comment" :title="__('mobile.checkout.comment_title')" :open="$comment !== '' || $errors->has('comment')">
                <x-storefront.field prefix="co-note" name="comment" type="textarea" :label="__('storefront_sales.fields.comment')" maxlength="2000" />
            </x-storefront.collapse>
        </div>
    </div>

    {{-- SF-45: order summary; the delivery price and the total follow the chosen method. --}}
    <aside class="h-fit space-y-4 rounded-card border border-line p-4 lg:sticky lg:top-4" aria-label="{{ __('storefront_sales.checkout.your_order') }}">
        <h2 class="text-lg font-semibold">{{ __('storefront_sales.checkout.your_order') }}</h2>
        @if ($summary !== null)
            @foreach (['order' => $orderLines, 'reservation' => $reservationLines] as $blockKey => $blockLines)
                @if ($blockLines !== [])
                    <div data-checkout-block="{{ $blockKey }}">
                        @if ($hasOrder && $hasReservation)
                            <h3 class="font-body mb-1 font-semibold">{{ __('storefront_sales.checkout.block_'.$blockKey) }}</h3>
                        @endif
                        <ul class="space-y-1 text-sm">
                            @foreach ($blockLines as $line)
                                @php($lineDiscount = $promo['pricing']?->lineDiscount($line->item->id) ?? 0)
                                <li class="flex justify-between gap-3"><span>{{ $line->product?->name }} × {{ $line->qty }}{{ $line->bundle !== null ? view('storefront.partials.bundle-line', ['bundle' => $line->bundle]) : '' }}</span>
                                    <span class="flex-none text-right">
                                        @if ($lineDiscount > 0)
                                            <s class="block text-muted" data-line-old>{{ \App\Support\Money::format($line->lineTotal) }}</s>
                                            <span data-line-new>{{ \App\Support\Money::format($line->lineTotal - $lineDiscount) }}</span>
                                            @foreach ($promo['pricing']->lineNotes($line->item->id) as $note)
                                                <span class="block text-xs text-success-ink" data-line-rule>{{ $note }}</span>
                                            @endforeach
                                        @else
                                            {{ \App\Support\Money::format($line->lineTotal) }}
                                        @endif
                                    </span></li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            @endforeach
        @endif
        @if ($summary !== null && $hasOrder)
            @include('livewire.storefront.partials.promo-box')
        @endif
        <dl class="space-y-1 border-t border-line pt-3 text-sm">
            @if ($hasOrder || ! $hasReservation)
                <div class="flex justify-between"><dt>{{ __($hasReservation ? 'storefront_sales.checkout.order_total' : 'storefront_sales.cart.items_total') }}</dt><dd>{{ \App\Support\Money::format($summary !== null ? $summary->itemsTotal : 0) }}</dd></div>
                @foreach ($promo['pricing']?->rows() ?? [] as $row)
                    <div class="flex justify-between gap-3 text-success-ink" data-auto-discount data-announce-change="{{ __('a11y.announce.discount') }}"><dt>{{ $row['label'] }}</dt><dd class="flex-none">−{{ \App\Support\Money::format($row['amount']) }}</dd></div>
                @endforeach
                @if ($promo['applied'] && $promo['discount'] > 0)
                    <div class="flex justify-between text-success-ink" data-promo-discount data-announce-change="{{ __('a11y.announce.discount') }}"><dt>{{ __('promo.box.discount', ['code' => $promo['code']]) }}</dt><dd>−{{ \App\Support\Money::format($promo['discount']) }}</dd></div>
                @endif
<?php if (($points['points'] ?? 0) > 0): ?>
                <div class="flex justify-between text-success-ink" data-points-discount data-announce-change="{{ __('a11y.announce.points') }}"><dt>{{ __('loyalty.order.paid') }}</dt><dd>−{{ \App\Support\Money::format($points['points'] * 100) }}</dd></div>
<?php endif; ?>
                <div class="flex justify-between"><dt>{{ __('storefront_sales.checkout.delivery_price') }}</dt><dd data-delivery-price data-announce-change="{{ __('a11y.announce.delivery') }}">{{ $deliveryLabel ?? ($deliveryPrice === 0 ? __('storefront_sales.checkout.free') : \App\Support\Money::format($deliveryPrice)) }}</dd></div>
            @endif
            @if ($hasReservation)
                <div class="flex justify-between" data-reservation-total><dt>{{ __('storefront_sales.checkout.reservation_total') }}</dt><dd>{{ \App\Support\Money::format($summary->reservationTotal) }}</dd></div>
            @endif
            <div class="flex justify-between border-t border-line pt-2 text-lg font-semibold"><dt>{{ __('storefront_sales.checkout.total') }}</dt><dd data-total data-announce-change="{{ __('a11y.announce.total') }}">{{ \App\Support\Money::format($total + ($hasReservation && $summary !== null ? $summary->reservationTotal : 0)) }}</dd></div>
<?php if (($certificate['amount'] ?? 0) > 0): ?>
            <div class="flex justify-between gap-3 text-success-ink" data-certificate-paid data-announce-change="{{ __('a11y.announce.certificate') }}"><dt>{{ __('certificates.tender.paid', ['code' => $certificate['applied']['tail']]) }}</dt><dd class="flex-none">−{{ \App\Support\Money::format($certificate['amount']) }}</dd></div>
            <div class="flex justify-between text-lg font-semibold" data-certificate-due><dt>{{ __('certificates.tender.due') }}</dt><dd>{{ \App\Support\Money::format($total + ($hasReservation && $summary !== null ? $summary->reservationTotal : 0) - $certificate['amount']) }}</dd></div>
<?php endif; ?>
        </dl>
<?php if (! empty($accrualHint)): ?>
        <p class="text-sm text-ink-mid" data-accrual-hint>{{ $accrualHint }}</p>
<?php endif; ?>
<?php if (! empty($points)): ?>
@include('livewire.storefront.partials.points-box')
<?php endif; ?>

        @if ($promo['pricing']?->partial)
            <p class="text-sm text-ink-soft" role="status" data-discount-partial>{{ __('discounts.cart.partial') }}</p>
        @endif

        @if ($hasOrder && $summary !== null && $summary->minOrderMissing > 0)
            <p class="rounded-btn border border-warn-line bg-warn-wash p-2 text-sm text-warn-ink" data-min-order>
                {{ __('storefront_sales.checkout.min_order', ['min' => \App\Support\Money::format($summary->minOrderAmount), 'missing' => \App\Support\Money::format($summary->minOrderMissing)]) }}
            </p>
        @endif

        @if ($hasOrder && $hasReservation)
            {{-- MR-05: two requests, two numbers. --}}
            <p class="rounded-btn border border-line-strong bg-surface-2 p-2 text-sm text-ink-high" data-mixed-note>{{ __('storefront_sales.checkout.mixed_note') }}</p>
        @endif

        @if ($ageLevel)
            <x-storefront.age-confirm prefix="co" :level="$ageLevel" />
        @endif
        @if ($askReviewRequest)
            {{-- RV-27: unchecked by default. --}}
            <label class="flex cursor-pointer items-start gap-3 text-sm" data-review-request>
                <input type="checkbox" wire:model="reviewRequest" class="mt-0.5 h-4 w-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                <span>{{ __('storefront_sales.checkout.review_request') }}</span>
            </label>
        @endif
        <x-storefront.consent prefix="co" :link="$consentLink" />
        @if ($marketingCheckbox !== null)
            <x-storefront.marketing-consent prefix="co" :link="$marketingCheckbox" />
        @endif
        <x-storefront.guard />

        <button type="submit" data-tg-main wire:loading.attr="disabled" wire:target="submit" class="w-full rounded-btn bg-primary px-4 py-3 font-medium text-on-primary hover:opacity-90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-60 max-md:hidden">
            <span wire:loading.remove wire:target="submit">{{ __($hasOrder && $hasReservation ? 'storefront_sales.checkout.submit_both' : ($hasReservation ? 'storefront_sales.checkout.submit_reserve' : 'storefront_sales.checkout.submit')) }}</span>
            <span wire:loading wire:target="submit">{{ __('storefront_sales.checkout.sending') }}</span>
        </button>
<?php if (! empty($carrierName)): ?>
        <p class="text-xs text-muted" data-carrier-disclosure>{{ __('delivery.checkout.disclosure', ['carrier' => $carrierName]) }}@if ($consentLink['url']) <a href="{{ $consentLink['url'] }}" class="text-primary underline" target="_blank" rel="noopener">{{ __('delivery.checkout.policy') }}<span class="sr-only">{{ __('a11y.new_tab') }}</span></a>@endif</p>
<?php endif; ?>
        <a href="{{ route('cart') }}" class="flex min-h-11 items-center justify-center text-center text-sm text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('storefront_sales.checkout.back_to_cart') }}</a>
    </aside>

    {{-- MB-08: on a phone the total and the submit button stand in a sticky bar at the bottom edge (the bottom nav is off on this page). --}}
    <div class="shop-sticky-bar md:hidden" data-sticky-checkout-bar>
        <div class="mx-auto flex w-full max-w-7xl items-center gap-3">
            <p class="min-w-0 flex-1">
                <span class="block text-xs text-muted">{{ __('storefront_sales.checkout.total') }}</span>
                <span class="block truncate text-lg font-bold leading-tight" data-sticky-total>{{ \App\Support\Money::format($total + ($hasReservation && $summary !== null ? $summary->reservationTotal : 0) - ($certificate['amount'] ?? 0)) }}</span>
            </p>
            <button type="submit" data-tg-main wire:loading.attr="disabled" wire:target="submit" class="flex min-h-11 flex-none items-center justify-center rounded-btn bg-primary px-5 py-2 font-medium text-on-primary hover:opacity-90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-60" data-sticky-submit>
                <span wire:loading.remove wire:target="submit">{{ __($hasOrder && $hasReservation ? 'storefront_sales.checkout.submit_both' : ($hasReservation ? 'storefront_sales.checkout.submit_reserve' : 'storefront_sales.checkout.submit')) }}</span>
                <span wire:loading wire:target="submit">{{ __('storefront_sales.checkout.sending') }}</span>
            </button>
        </div>
    </div>
</form>
