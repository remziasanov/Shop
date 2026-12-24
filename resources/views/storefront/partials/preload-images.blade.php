{{-- Preload of the first image of a page (NF-03, PB-05). --}}
@foreach ($images as $image)
    <link rel="preload" as="image" href="{{ $image['href'] }}" imagesrcset="{{ $image['srcset'] }}" imagesizes="{{ $image['sizes'] }}"@if ($image['media']) media="{{ $image['media'] }}"@endif>
@endforeach
