@extends('storefront.layouts.app')

@section('content')
    @include('storefront.partials.breadcrumbs')

    @if ($preview)
        <p class="mb-4 rounded-card border border-warn-line bg-warn-wash p-3 text-warn-ink" role="status" data-draft-banner>{{ __('blog.storefront.draft_banner') }}</p>
    @endif

    <article>
        <div class="max-w-3xl">
            <h1 class="break-words text-2xl font-semibold md:text-3xl">{{ $post->title }}</h1>
            @if ($metaLine !== [] || $rubric)
                <p class="mt-2 flex flex-wrap items-center gap-x-2 text-sm text-muted">
                    @if ($metaLine !== [])
                        <span>{{ implode(' · ', $metaLine) }}</span>
                    @endif
                    @if ($rubric)
                        @if ($metaLine !== [])
                            <span aria-hidden="true">·</span>
                        @endif
                        <a href="{{ $rubric['url'] }}" class="inline-flex min-h-11 items-center hover:text-primary hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ $rubric['name'] }}</a>
                    @endif
                </p>
            @endif

            @if ($post->cover_path)
                @php($large = $post->coverSize(\App\Models\BlogPost::COVER_LARGE))
                @php($medium = $post->coverSize(\App\Models\BlogPost::COVER_MEDIUM))
                <img src="{{ $post->coverUrl(\App\Models\BlogPost::COVER_MEDIUM) }}"
                     @if ($large && $medium && $large[0] > $medium[0]) srcset="{{ $post->coverUrl(\App\Models\BlogPost::COVER_MEDIUM) }} {{ $medium[0] }}w, {{ $post->coverUrl(\App\Models\BlogPost::COVER_LARGE) }} {{ $large[0] }}w" sizes="(min-width: 800px) 768px, 100vw" @endif
                     alt="{{ $post->cover_alt }}" width="{{ $medium[0] ?? null }}" height="{{ $medium[1] ?? null }}" fetchpriority="high" class="mt-4 h-auto w-full rounded-card">
            @endif

            @if ($content !== '')
                <x-storefront.prose class="mt-4 overflow-x-auto break-words">{!! $content !!}</x-storefront.prose>
            @endif
        </div>

        @if ($blocksHtml !== '')
            <div class="mt-8">{!! $blocksHtml !!}</div>
        @endif
    </article>

    @unless ($preview)
        @include('storefront.partials.telegram-links', ['param' => 'b_'.$post->id, 'shareName' => $post->title])
    @endunless

    {!! $related !!}

    @unless ($preview)
        <p class="mt-6">
            <a href="{{ route('blog.index') }}" class="inline-flex min-h-11 items-center text-sm font-medium text-primary hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('blog.storefront.all_posts') }}</a>
        </p>
    @endunless
@endsection
