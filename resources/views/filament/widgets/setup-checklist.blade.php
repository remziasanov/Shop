<x-filament-widgets::widget>
    @if ($state !== null)
        <x-filament::section>
            <div data-testid="setup-checklist">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">
                        {{ __('help.checklist.heading', ['done' => $state->done(), 'total' => $state->total()]) }}
                    </h2>
                    @if ($editable)
                        <x-filament::button color="gray" size="sm" wire:click="hide" wire:confirm="{{ __('help.checklist.hide_confirm') }}">
                            {{ __('help.checklist.hide') }}
                        </x-filament::button>
                    @endif
                </div>

                <ul class="mt-3 divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($state->steps as $row)
                        <li class="flex flex-wrap items-start gap-x-3 gap-y-2 py-3" wire:key="step-{{ $row['step']->key }}">
                            <x-filament::icon
                                :icon="$row['done'] ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-circle'"
                                aria-hidden="true"
                                :class="$row['done'] ? 'h-5 w-5 shrink-0 text-success-600 dark:text-success-400' : 'h-5 w-5 shrink-0 text-warning-600 dark:text-warning-400'"
                            />
                            <div class="min-w-0 flex-1 text-sm">
                                <h3 class="font-medium text-gray-950 dark:text-white">{{ $row['step']->title() }}</h3>
                                <p class="text-gray-500 dark:text-gray-400">
                                    <span class="font-medium">{{ $row['done'] ? __('help.checklist.done') : __('help.checklist.todo') }}.</span>
                                    {{ $row['step']->text() }}
                                </p>
                            </div>
                            <div class="flex shrink-0 items-center gap-3 text-sm">
                                <a href="{{ $row['step']->url() }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">
                                    {{ __('help.checklist.open') }}<span class="sr-only">: {{ $row['step']->title() }}</span>
                                </a>
                                @if ($editable && $row['step']->manual)
                                    @if ($row['done'])
                                        <x-filament::button color="gray" size="sm" wire:click="uncheck('{{ $row['step']->key }}')">
                                            {{ __('help.checklist.uncheck') }}<span class="sr-only">: {{ $row['step']->title() }}</span>
                                        </x-filament::button>
                                    @else
                                        <x-filament::button size="sm" wire:click="check('{{ $row['step']->key }}')">
                                            {{ __('help.checklist.check') }}<span class="sr-only">: {{ $row['step']->title() }}</span>
                                        </x-filament::button>
                                    @endif
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            </div>
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
