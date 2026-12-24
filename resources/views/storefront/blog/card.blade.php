{{-- Article card (BL-08): the list of the blog and the «Статьи» block. $card is an App\Services\Blog\BlogPostCard; $heading the tag of the title, $eager the first cards of a list. --}}
@php($tag = $heading ?? 'h3')
<article class="flex h-full flex-col overflow-hidden rounded-card border border-line bg-surface">
    @if ($card->image)
        <img src="{{ $card->image }}" alt="{{ $card->imageAlt }}" width="{{ $card->imageWidth }}" height="{{ $card->imageHeight }}" class="h-auto w-full" @unless ($eager ?? false) loading="lazy" decoding="async" @endunless>
    @else
        <span class="block aspect-video bg-surface-2" aria-hidden="true"></span>
    @endif
    <div class="flex flex-1 flex-col gap-2 p-4">
        @if ($card->rubric)
            <p class="text-sm text-muted">{{ $card->rubric }}</p>
        @endif
        <{{ $tag }} class="font-semibold leading-snug">
            <a href="{{ $card->url }}" class="inline-block min-h-11 break-words hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ $card->title }}</a>
        </{{ $tag }}>
        @if ($card->excerpt !== '')
            <p class="text-sm text-ink-soft">{{ $card->excerpt }}</p>
        @endif
        @if ($card->date || $card->author)
            <p class="mt-auto text-sm text-muted">{{ implode(' · ', array_filter([$card->date, $card->author])) }}</p>
        @endif
    </div>
</article>
