{{-- VR-14: see the reservation form; an inquiry is possible in every mode but the showcase. --}}
@php($variantMode = $product !== null && $product->has_variants)
@php($canInquire = $actions !== null && ($variantMode ? $actions->mode !== \App\Enums\SalesMode::Showcase : $actions->canInquire))
{{-- AN-10: the root holds the Livewire snapshot with the contacts of a signed-in customer. --}}
<div class="ym-hide-content ym-disable-keys" x-data="{ open: @js((bool) ($open && $product !== null && $canInquire)) }" @if ($variantMode) x-cloak x-show="current && current.can.inquire" x-effect="$wire.variantId = current ? current.id : 0" @endif{!! ($bundleChoice ?? false) ? ' x-effect="$wire.choice = $store.bundleChoice.snapshot()"' : '' !!}>
    @if ($product !== null && $canInquire && $mustSignIn)
        <a href="{{ route('customer.login') }}" data-action="inquiry-login"
           class="inline-block rounded-btn border border-primary px-6 py-3 font-medium text-primary hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">{{ __('account.actions.login_to_inquire') }}</a>
    @elseif ($product !== null && $canInquire)
        <button type="button" @click="open = true" aria-haspopup="dialog" data-action="inquiry"
                class="rounded-btn border border-primary px-6 py-3 font-medium text-primary hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">{{ __('storefront.actions.inquiry') }}</button>

        <x-storefront.modal id="inquiry-{{ $productId }}" :title="__('storefront_sales.inquiry.title')">
            <form wire:submit="submit" class="space-y-4" novalidate @if (\App\Support\TelegramMode::active()) data-tg-checkout @unless (session(\App\Support\TelegramMode::CHAT_KEY)) data-tg-write @endunless @endif>
                <p class="text-sm text-ink-mid">{{ __('storefront_sales.inquiry.text') }}</p>{!! ($bundleChoice ?? false) ? '<p class="text-sm font-medium" data-choice-summary x-text="$store.bundleChoice.summary()"></p>' : '' !!}
                @if ($variantMode)
                    <p class="text-sm font-medium" data-variant-label x-text="current ? current.label : ''"></p>
                @endif
                <x-storefront.form-error />

                <x-storefront.field prefix="iq" name="name" :label="__('storefront_sales.fields.name')" required autocomplete="name" maxlength="150" />
                <x-storefront.field prefix="iq" name="phone" type="tel" :label="__('storefront_sales.fields.phone')" required autocomplete="tel" inputmode="tel"
                                    :placeholder="__('storefront_sales.checkout.phone_placeholder')" x-data="phoneMask" x-on:input="format($event)" />
                <x-storefront.field prefix="iq" name="email" type="email" :label="__('storefront_sales.fields.email')" autocomplete="email" maxlength="190" />
                <x-storefront.phone-verify prefix="iq-pv" :active="$pvActive" :method="$pvMethod" :can-sms="$pvCanSms" :resend-at="$pvResendAt" :phone="$pvPhone" :locked="$accountLocked" />
                <x-storefront.field prefix="iq" name="qty" type="number" :label="__('storefront_sales.fields.qty')" min="1" />
                <x-storefront.field prefix="iq" name="comment" type="textarea" :label="__('storefront_sales.fields.comment')" maxlength="2000" />
                <x-storefront.consent prefix="iq" :link="$consentLink" />
                <x-storefront.guard />

                <div class="flex flex-wrap justify-end gap-2">
                    <button type="button" @click="open = false" class="rounded-btn border border-line-strong px-4 py-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('storefront_sales.modal.cancel') }}</button>
                    <button type="submit" data-tg-main wire:loading.attr="disabled" wire:target="submit" class="rounded-btn bg-primary px-6 py-2 font-medium text-on-primary hover:opacity-90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-60">{{ __('storefront_sales.inquiry.submit') }}</button>
                </div>
            </form>
        </x-storefront.modal>
    @endif
</div>
