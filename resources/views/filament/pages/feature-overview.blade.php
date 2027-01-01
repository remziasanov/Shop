<x-filament-panels::page>
    <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('help_features.page.intro') }}</p>

    @foreach ($this->groups() as $group)
        <x-filament::section :heading="$group['area']->label()">
            <ul class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($group['features'] as $feature)
                    @php
                        $on = $feature->isOn();
                        $blocked = $on && $feature->unmet() !== [];
                    @endphp
                    <li class="space-y-2 py-4 first:pt-0 last:pb-0" data-feature="{{ $feature->key }}">
                        <div class="flex flex-wrap items-center gap-3">
                            <h3 class="font-medium text-gray-950 dark:text-white">{{ $feature->title() }}</h3>
                            <x-filament::badge :color="$blocked ? 'warning' : ($on ? 'success' : 'gray')">
                                {{ __('help_features.page.'.($blocked ? 'blocked' : ($on ? 'on' : 'off'))) }}
                            </x-filament::badge>
                        </div>

                        <p class="text-sm text-gray-700 dark:text-gray-300">{{ $feature->description() }}</p>

                        @if ($feature->dependencies !== [])
                            <div class="text-sm text-gray-600 dark:text-gray-400">
                                <p class="font-medium">{{ __('help_features.page.needs') }}:</p>
                                <ul class="list-disc ps-5">
                                    @foreach ($feature->dependencies as $dependency)
                                        <li>
                                            {{ $dependency->text() }}
                                            @if ($dependency->checkable())
                                                — {{ __('help_features.page.'.($dependency->met() ? 'met' : 'unmet')) }}
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        <p class="text-sm">
                            <x-filament::link :href="$feature->url()" :aria-label="__('help_features.page.open_named', ['name' => $feature->title()])">
                                {{ __('help_features.page.open') }}
                            </x-filament::link>
                            <span class="text-gray-500 dark:text-gray-400">({{ $feature->location() }})</span>
                        </p>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
