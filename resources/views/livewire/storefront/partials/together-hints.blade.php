{{-- BT-06: «add the companion» hints of «Купите вместе». $hints: list<{text, url}>. --}}
@foreach ($hints as $hint)
    <a href="{{ $hint['url'] }}" class="mt-2 flex min-h-11 items-center rounded-btn border border-line bg-surface-2 p-2 text-sm text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-together-hint>{{ $hint['text'] }}</a>
@endforeach
