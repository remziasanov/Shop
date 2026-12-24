{{-- RV-05: the code page of a guest; photos are attached here, after the contact is confirmed. --}}
@extends('storefront.layouts.app')

@section('content')
    <x-account.card :title="__('reviews.confirm.title')" :lead="__('reviews.confirm.lead_'.$draft['channel'], ['contact' => $draft['contact']])">
        @if (session('review_status'))
            <p class="mb-4 text-sm text-success-deep" role="status">{{ session('review_status') }}</p>
        @endif
        <form method="post" action="{{ route('reviews.confirm.store', $product->slug) }}" enctype="multipart/form-data" class="space-y-4">
            @csrf
            @unless ($verified)
                <x-account.field name="code" :label="__('reviews.confirm.code')" prefix="review" inputmode="numeric" autocomplete="one-time-code" maxlength="10" />
            @endunless
            @if (app(\App\Settings\ReviewSettings::class)->photos_enabled)
                <div>
                    <label for="review-photos" class="mb-1 block text-sm font-medium">{{ __('reviews.form.photos') }}</label>
                    <input id="review-photos" type="file" name="photos[]" multiple accept="image/jpeg,image/png,image/webp" class="block w-full text-sm">
                    <p class="mt-1 text-xs text-muted">{{ __('reviews.form.photos_hint') }}</p>
                </div>
            @endif
            <x-account.button>{{ __('reviews.confirm.submit') }}</x-account.button>
        </form>
        @unless ($verified)
            <form method="post" action="{{ route('reviews.confirm.resend', $product->slug) }}" class="mt-4">
                @csrf
                <x-account.button variant="secondary" class="text-sm">{{ __('reviews.confirm.resend') }}</x-account.button>
            </form>
        @endunless
    </x-account.card>
@endsection
