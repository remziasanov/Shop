@extends('storefront.layouts.app')

@section('content')
    @include('storefront.partials.breadcrumbs')

    <h1 class="mb-4 text-2xl font-bold md:text-3xl">{{ $heading }}</h1>

    <ul class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        @foreach ($tiles as $tile)
            <li>
                <a href="{{ $tile['url'] }}" class="flex h-full flex-col overflow-hidden rounded-card border border-line bg-surface hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                    @if ($tile['image'])
                        <img src="{{ $tile['image'] }}" alt="" width="800" height="800" class="aspect-square w-full object-cover" @if ($loop->index >= 4) loading="lazy" @endif decoding="async">
                    @else
                        <span class="block aspect-square bg-surface-2" aria-hidden="true"></span>
                    @endif
                    <span class="p-3">
                        <span class="block break-words font-medium">{{ $tile['name'] }}</span>
                        @if ($tile['summary'])
                            <span class="mt-1 block break-words text-sm text-ink-soft">{{ $tile['summary'] }}</span>
                        @endif
                        <span class="mt-1 block text-sm text-muted">{{ trans_choice('blocks.storefront.products_count', $tile['count']) }}</span>
                    </span>
                </a>
            </li>
        @endforeach
    </ul>

    <div class="mt-6">
        {{ $paginator->links('storefront.partials.pagination') }}
    </div>
@endsection
