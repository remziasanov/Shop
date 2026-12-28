{{-- AX-12: several «Подробнее» buttons lead to different places: a screen reader also hears the title of the slide. --}}
{{ $slide['buttonText'] }}@if ($slide['title'] && mb_strtolower(trim((string) $slide['buttonText'])) === mb_strtolower(__('home.storefront.more')))<span class="sr-only">: {{ $slide['title'] }}</span>@endif
