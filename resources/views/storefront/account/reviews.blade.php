{{-- RV-22: «Мои отзывы». --}}
@extends('storefront.layouts.app')

@section('content')
    <div class="mx-auto w-full max-w-3xl py-6">
        <p class="text-sm"><a href="{{ route('account') }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('account.index.title') }}</a></p>
        <h1 class="mt-2 text-2xl font-bold md:text-3xl">{{ __('reviews.cabinet.title') }}</h1>
        <div class="mt-4"><x-account.errors /></div>
        @if (session('review_status'))
            <p class="mb-4 rounded-btn border border-success-line bg-success-wash px-3 py-2 text-sm text-success-deep" role="status">{{ session('review_status') }}</p>
        @endif

        @if ($reminders)
            <form method="post" action="{{ route('customer.reviews.reminders') }}" class="mt-2 flex flex-wrap items-center gap-3">
                @csrf
                <label class="flex min-h-11 items-center gap-3 text-sm">
                    <input type="checkbox" name="remind" value="1" @checked($remind) class="h-5 w-5">
                    <span>{{ __('reviews.cabinet.remind') }}</span>
                </label>
                <x-account.button variant="secondary" class="text-sm">{{ __('reviews.cabinet.save') }}</x-account.button>
            </form>
        @endif

        <h2 class="mt-6 text-lg font-semibold">{{ __('reviews.cabinet.mine') }}</h2>
        @if ($reviews->isEmpty())
            <p class="mt-2 text-muted">{{ __('reviews.cabinet.none') }}</p>
        @endif
        <ul class="mt-3 space-y-4">
            @foreach ($reviews as $review)
                <li>
                    <p class="mb-1 font-medium">
                        @if ($review->product->deleted_at === null)
                            <a href="{{ route('product.show', $review->product->slug) }}#reviews" class="text-primary underline">{{ $review->product->name }}</a>
                        @else
                            {{ $review->product->name }}
                        @endif
                    </p>
                    @include('storefront.reviews.own', ['review' => $review, 'canEdit' => in_array($review->id, $editable, true)])
                </li>
            @endforeach
        </ul>

        <h2 class="mt-8 text-lg font-semibold">{{ __('reviews.cabinet.waiting') }}</h2>
        @if ($waiting->isEmpty())
            <p class="mt-2 text-muted">{{ __('reviews.cabinet.waiting_none') }}</p>
        @endif
        <ul class="mt-3 divide-y divide-line">
            @foreach ($waiting as $product)
                <li class="flex flex-wrap items-center gap-3 py-3" data-waiting>
                    @if ($product->mainImage)
                        <img src="{{ $product->mainImage->urlSmall() }}" alt="" width="56" height="56" loading="lazy" class="h-14 w-14 rounded-tile object-cover">
                    @endif
                    <span class="min-w-0 flex-1 break-words">{{ $product->name }}</span>
                    <a href="{{ route('product.show', $product->slug) }}#reviews" class="inline-flex min-h-11 items-center rounded-btn bg-primary px-4 text-sm font-medium text-on-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('reviews.cabinet.leave') }}</a>
                </li>
            @endforeach
        </ul>
    </div>
@endsection
