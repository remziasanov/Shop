@extends('storefront.layouts.app')

@section('content')
    @include('storefront.partials.breadcrumbs')

    <h1 class="text-2xl font-semibold">{{ $heading }}</h1>
    @if (filled($intro))
        <p class="mt-2 max-w-3xl whitespace-pre-line text-ink-soft">{{ $intro }}</p>
    @endif
    <div class="mt-6">{!! $listHtml !!}</div>
@endsection
