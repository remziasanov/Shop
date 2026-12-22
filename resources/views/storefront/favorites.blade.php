@extends('storefront.layouts.app')

@section('content')
    @include('storefront.partials.breadcrumbs', ['breadcrumbs' => [
        ['name' => __('storefront.breadcrumbs.home'), 'url' => route('home')],
        ['name' => __('wishlist.title'), 'url' => null],
    ]])

    {{-- data-wl-refresh: the script asks the server for the current list instead of its 5 minute copy. --}}
    <div data-wl-refresh>
        <h1 class="mb-4 text-2xl font-bold md:text-3xl">{{ __('wishlist.title') }}</h1>

        @if ($isGuestVisitor && $accountLinks && $cards !== [])
            <p class="mb-4 rounded-card border border-line bg-surface-2 p-3 text-sm text-ink-soft" data-wl-login-hint>
                {{ __('wishlist.login_hint') }}
                <a href="{{ route('customer.login') }}" class="font-semibold text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('wishlist.login') }}</a>
            </p>
        @endif

        @if ($cards === [])
            <div class="rounded-card border border-dashed border-line-strong p-6 text-center" data-wl-empty>
                <p class="text-ink-mid">{{ __('wishlist.empty') }}</p>
                <a href="{{ route('catalog.index') }}" class="mt-4 inline-flex min-h-11 items-center rounded-btn bg-primary px-5 py-2 font-medium text-on-primary hover:opacity-90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">{{ __('wishlist.to_catalog') }}</a>
            </div>
        @else
            <x-storefront.card-grid :theme="$theme ?? null" :columns="$gridColumns" :mobile-columns="$mobileColumns ?? 2">
                @foreach ($cards as $card)
                    <li>@include('storefront.partials.product-card', ['view' => $card, 'eager' => $loop->index < 4])</li>
                @endforeach
            </x-storefront.card-grid>
        @endif

        {{ $paginator->links('storefront.partials.pagination') }}
    </div>
@endsection
