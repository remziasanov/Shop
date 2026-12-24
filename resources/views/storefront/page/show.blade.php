@extends('storefront.layouts.app')

@if ($preloadImages !== [])
    @push('head')
        @include('storefront.partials.preload-images', ['images' => $preloadImages])
    @endpush
@endif

@section('content')
    @include('storefront.partials.breadcrumbs')

    <article class="max-w-3xl">
        <h1 class="text-2xl font-semibold">{{ $page->title }}</h1>
        <x-storefront.prose class="mt-4">{!! $content !!}</x-storefront.prose>
    </article>
@if ($blocksHtml !== '')
    <div class="mt-8">{!! $blocksHtml !!}</div>
@endif
@endsection
