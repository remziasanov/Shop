@extends('storefront.layouts.app')

@if ($preloadImages !== [])
    @push('head')
        @include('storefront.partials.preload-images', ['images' => $preloadImages])
    @endpush
@endif

@section('content')
    @include('storefront.partials.breadcrumbs')

    <h1 class="mb-4 text-2xl font-bold md:text-3xl">{{ $collection->name }}</h1>
    @include('storefront.partials.telegram-links', ['param' => 'k_'.$collection->id, 'shareName' => $collection->name, 'class' => '-mt-2 mb-4 inline-flex min-h-11 items-center gap-2 rounded-btn border border-line-strong px-4 text-sm font-medium hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary'])

    @if ($description !== '')
        <x-storefront.prose class="mb-6 max-w-3xl">{!! $description !!}</x-storefront.prose>
    @endif

    @if ($blocksTopHtml !== '')
        <div>{!! $blocksTopHtml !!}</div>
    @endif

    @include('storefront.partials.listing')

    @if ($isEmpty)
        <p class="mt-4 text-center">
            <a href="{{ route('catalog.index') }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('collections.storefront.to_catalog') }}</a>
        </p>
    @endif

    @if ($blocksBottomHtml !== '')
        <div class="mt-8">{!! $blocksBottomHtml !!}</div>
    @endif
@endsection
