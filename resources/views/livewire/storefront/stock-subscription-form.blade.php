{{-- BS-01, BS-02: «Сообщить о поступлении». With variants the picker of the page (`current`) shows the button for the variants that are out of stock. --}}
@php($key = $variantMode ? '(current ? current.id : 0)' : '0')
{{-- AN-10: the root holds the Livewire snapshot with the contacts of a signed-in customer. --}}
<div class="ym-hide-content ym-disable-keys" x-data="{ open: @js((bool) ($open && $shown)) }" data-stock-subscription @if ($variantMode) x-cloak x-show="current && current.can.notify" x-effect="$wire.variantId = current ? current.id : 0" @endif>
    @if ($shown)
        <p x-cloak x-show="$wire.subscribed.includes({{ $key }})" class="py-3 font-medium text-ink-mid" data-notify-subscribed>{{ __('back_in_stock.subscribed') }}</p>
        <button type="button" x-show="! $wire.subscribed.includes({{ $key }})" @click="$wire.sent = false; open = true" aria-haspopup="dialog" data-action="notify" data-sticky-label="{{ __('back_in_stock.button_short') }}"
                class="rounded-btn bg-primary px-6 py-3 font-medium text-on-primary hover:opacity-90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">{{ __('back_in_stock.button') }}</button>

        <x-storefront.modal id="notify-{{ $productId }}" :title="__('back_in_stock.title')">
            <p x-cloak x-show="$wire.sent" role="status" class="rounded-btn border border-line bg-surface-2 px-3 py-3 font-medium" data-notify-sent data-announce-change="{{ __('a11y.announce.form') }}">{{ __('back_in_stock.sent') }}</p>
            <form wire:submit="submit" x-show="! $wire.sent" class="space-y-4" novalidate>
                @if ($variantMode)
                    <p class="text-sm font-medium" data-variant-label x-text="current ? current.label : ''"></p>
                @endif
                <x-storefront.form-error />

                @if ($guestEmail)
                    <x-storefront.field prefix="bs" name="email" type="email" :label="__('storefront_sales.fields.email')" required autocomplete="email" maxlength="190" />
                    <x-storefront.consent prefix="bs" :link="$consentLink" />
                @elseif ($customer !== null && $account !== null)
                    <fieldset data-notify-channel>
                        <legend class="mb-1 text-sm font-medium">{{ __('back_in_stock.channel') }}</legend>
                        @foreach (\App\Enums\StockSubscriptionChannel::cases() as $case)
                            <label class="flex min-h-11 items-center gap-3 text-sm">
                                <input type="radio" wire:model="channel" value="{{ $case->value }}" class="h-5 w-5 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                                <span>{{ $case->label() }}@if ($case === \App\Enums\StockSubscriptionChannel::Email): <span class="break-all">{{ $customer->email }}</span>@endif</span>
                            </label>
                        @endforeach
                    </fieldset>
                @elseif ($customer !== null)
                    <p class="text-sm" data-notify-email>{{ __('back_in_stock.to_email') }} <span class="break-all font-medium">{{ $customer->email }}</span></p>
                @else
                    <p class="text-sm" data-notify-telegram>{{ __('back_in_stock.to_telegram') }}</p>
                @endif

                <div class="absolute -left-[9999px] h-0 w-0 overflow-hidden" aria-hidden="true">
                    <label>Website <input type="text" wire:model="website" tabindex="-1" autocomplete="off"></label>
                </div>

                <p class="text-xs text-muted">{{ __($customer !== null ? 'back_in_stock.hint.customer' : 'back_in_stock.hint.guest') }}</p>

                <div class="flex flex-wrap justify-end gap-2">
                    <button type="button" @click="open = false" class="rounded-btn border border-line-strong px-4 py-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('storefront_sales.modal.cancel') }}</button>
                    <button type="submit" data-tg-main wire:loading.attr="disabled" wire:target="submit" class="rounded-btn bg-primary px-6 py-2 font-medium text-on-primary hover:opacity-90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-60">{{ __('back_in_stock.submit') }}</button>
                </div>
            </form>
        </x-storefront.modal>
    @endif
</div>
