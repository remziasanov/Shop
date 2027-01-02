{{-- HN-10: table of contents, search and article. Links are plain links, so the keyboard and «назад» work as usual. --}}
<x-filament-panels::page>
    <div class="space-y-2">
        <label for="help-search" class="block text-sm font-medium text-gray-950 dark:text-white">{{ __('help_center.page.search') }}</label>
        <x-filament::input.wrapper>
            <x-filament::input id="help-search" type="search" wire:model.live.debounce.300ms="query" autocomplete="off" />
        </x-filament::input.wrapper>
    </div>

    @if ($this->searching())
        <section aria-labelledby="help-found">
            <h2 id="help-found" class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('help_center.page.found') }}</h2>
            <ul class="mt-2 space-y-4" role="list">
                @forelse ($this->results() as $row)
                    <li wire:key="found-{{ $row['article']->key }}">
                        <x-filament::link :href="static::getUrl(['article' => $row['article']->key])">{{ $row['article']->title() }}</x-filament::link>
                        <p class="text-sm text-gray-600 dark:text-gray-400">{{ $row['fragment'] }}</p>
                    </li>
                @empty
                    <li class="text-sm text-gray-600 dark:text-gray-400">{{ __('help_center.page.nothing') }}</li>
                @endforelse
            </ul>
        </section>
    @elseif ($article = $this->current())
        <article class="space-y-4" aria-labelledby="help-article-title">
            <h2 id="help-article-title" class="text-2xl font-bold text-gray-950 dark:text-white">{{ $article->title() }}</h2>
            <div class="fi-prose break-words">{!! $this->body($article) !!}</div>
            <p><x-filament::link :href="static::getUrl()">{{ __('help_center.page.back') }}</x-filament::link></p>
        </article>
    @else
        <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('help_center.page.intro') }}</p>
        @foreach ($this->groups() as $group => $articles)
            <x-filament::section>
                <h2 class="font-semibold text-gray-950 dark:text-white">{{ $group }}</h2>
                <ul class="mt-2 space-y-1" role="list">
                    @foreach ($articles as $entry)
                        <li><x-filament::link :href="static::getUrl(['article' => $entry->key])">{{ $entry->title() }}</x-filament::link></li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endforeach
    @endif
</x-filament-panels::page>
