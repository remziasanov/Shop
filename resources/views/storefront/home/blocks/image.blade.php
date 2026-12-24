{{-- «Изображение» block (PB-03): one processed image with a caption and an optional link. --}}
<section class="mb-8">
    <figure>
        @if ($url)
            <a href="{{ $url }}" class="block rounded-card focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
        @endif
        <img src="{{ $slide['src'] }}" srcset="{{ $slide['srcset'] }}" sizes="(min-width: 1280px) 1216px, 100vw"
             width="{{ $slide['width'] }}" height="{{ $slide['height'] }}" alt="{{ $slide['alt'] }}"
             class="h-auto w-full rounded-card" @if ($first) fetchpriority="high" @else loading="lazy" decoding="async" @endif>
        @if ($url)
            </a>
        @endif
        @if ($caption)
            <figcaption class="mt-2 text-sm text-ink-mid">{{ $caption }}</figcaption>
        @endif
    </figure>
</section>
