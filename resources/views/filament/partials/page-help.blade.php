{{-- HN-07: «Как это работает». The collapsed state is kept in the browser only; no request is sent. --}}
<section
    wire:ignore
    data-page-help="{{ $id }}"
    class="rounded-xl bg-white p-4 text-sm shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10"
    x-data="{
        open: true,
        key: @js('shop.page-help.'.$id),
        init() {
            try { this.open = window.localStorage.getItem(this.key) !== 'closed' } catch (e) {}
        },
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
            <span class="text-gray-500 dark:text-gray-400" aria-hidden="true" x-text="open ? '−' : '+'">−</span>
        </button>
    </h2>

    <ul id="page-help-{{ $id }}" class="mt-2 list-disc space-y-1 ps-5 text-gray-700 dark:text-gray-300" x-show="open">
        @foreach ($lines as $line)
            <li>{{ $line }}</li>
        @endforeach
    </ul>
</section>
