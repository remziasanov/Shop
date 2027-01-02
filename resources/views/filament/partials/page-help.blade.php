{{-- HN-07: «Как это работает». The collapsed state is kept in the browser only; no request is sent. It is read before
     the first render, and x-cloak hides the parts that depend on it until then, so a collapsed block does not flash. --}}
<section
    wire:ignore
    data-page-help="{{ $id }}"
    class="rounded-xl bg-white p-4 text-sm shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10"
    x-data="{
        open: (() => { try { return window.localStorage.getItem(@js('shop.page-help.'.$id)) !== 'closed' } catch (e) { return true } })(),
        key: @js('shop.page-help.'.$id),
        toggle() {
            this.open = ! this.open
            try { window.localStorage.setItem(this.key, this.open ? 'open' : 'closed') } catch (e) {}
        },
    }"
>
    <h2 class="font-semibold text-gray-950 dark:text-white">
        <button
            type="button"
            class="flex w-full items-center justify-between gap-3 rounded-md text-start focus-visible:outline-2 focus-visible:outline-primary-600"
            aria-expanded="true"
            x-bind:aria-expanded="open ? 'true' : 'false'"
            aria-controls="page-help-{{ $id }}"
            x-on:click="toggle()"
        >
            <span>{{ __('help_pages.title') }}</span>
            <span class="text-gray-500 dark:text-gray-400" aria-hidden="true" x-cloak x-text="open ? '−' : '+'">−</span>
        </button>
    </h2>

    <ul id="page-help-{{ $id }}" class="mt-2 list-disc space-y-1 ps-5 text-gray-700 dark:text-gray-300" x-show="open" x-cloak>
        @foreach ($lines as $line)
            <li>{{ $line }}</li>
        @endforeach
    </ul>

    @if ($links !== [])
        <p class="mt-2 text-gray-700 dark:text-gray-300" x-show="open" x-cloak>
            {{ __('help_center.more') }}:
            @foreach ($links as $link)
                <a href="{{ $link['url'] }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $link['title'] }}</a>@if (! $loop->last), @endif
            @endforeach
        </p>
    @endif
</section>
