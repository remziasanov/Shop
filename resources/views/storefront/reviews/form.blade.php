{{-- RV-06, RV-08: the review form (plain POST). $action; $prefix; $guest: ask the name and a contact; $phoneAllowed; $productId: of an order page form. --}}
@php($reviewSettings = app(\App\Settings\ReviewSettings::class))
@php($consentLink = app(\App\Services\Content\MenuService::class)->consentLink()['url'] ?? null)
@php($isActive = ! isset($productId) || (int) old('product_id') === $productId)
<form method="post" action="{{ $action }}" enctype="multipart/form-data" class="space-y-4" data-review-form>
    @csrf
    @if (isset($productId))
        <input type="hidden" name="product_id" value="{{ $productId }}">
    @endif
    <div class="absolute -left-[9999px] h-0 w-0 overflow-hidden" aria-hidden="true">
        <label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
    </div>
    <input type="hidden" name="form_token" value="{{ app(\App\Services\Sales\FormGuard::class)->issueToken() }}">

    @if ($guest)
        <x-account.field name="name" :label="__('reviews.form.name')" :prefix="$prefix" maxlength="60" autocomplete="name" />
        <x-account.field name="email" type="email" :label="__('reviews.form.email')" :prefix="$prefix" :required="! $phoneAllowed" autocomplete="email" :hint="__('reviews.form.email_hint')" />
        @if ($phoneAllowed)
            <x-account.field name="phone" type="tel" :label="__('reviews.form.phone')" :prefix="$prefix" :required="false" autocomplete="tel" :hint="__('reviews.form.phone_hint')" />
        @endif
    @endif

    @include('storefront.reviews.fields', [
        'prefix' => $prefix,
        'rating' => $isActive ? old('rating') : null,
        'body' => $isActive ? old('body') : null,
        'photos' => $reviewSettings->photos_enabled,
        'textRequired' => $reviewSettings->text_required,
    ])

    <label class="flex min-h-11 items-start gap-3 text-sm">
        <input type="checkbox" name="consent" value="1" required class="mt-0.5 h-5 w-5 flex-none rounded-btn border-line-heavy focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
        <span>{{ __('reviews.form.consent') }} <x-storefront.required-mark />
            @if ($consentLink)
                <a href="{{ $consentLink }}" target="_blank" rel="noopener" class="whitespace-nowrap text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('storefront_sales.checkout.consent_link') }}<span class="sr-only">{{ __('a11y.new_tab') }}</span></a>
            @endif
        </span>
    </label>

    <x-account.button>{{ __('reviews.form.submit') }}</x-account.button>
</form>
