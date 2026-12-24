{{-- BL-11: «Читайте также». --}}
<section class="mt-10" aria-label="{{ __('blog.storefront.related') }}">
    <h2 class="mb-3 text-xl font-bold md:text-2xl">{{ __('blog.storefront.related') }}</h2>
    <ul class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($cards as $card)
            <li>@include('storefront.blog.card', ['card' => $card])</li>
        @endforeach
    </ul>
</section>
