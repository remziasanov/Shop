<x-filament-panels::page>
    @if (app(\App\Services\System\Heartbeat::class)->isStale(5))
        <x-filament::section>
            @include('filament.partials.cron-warning')
        </x-filament::section>
    @endif

    {{-- HN-13: the rows under the headings of their groups, in the order of the enum. --}}
    @php($groups = collect($this->getResults())->groupBy(fn (\App\Services\System\CheckResult $result): string => $result->group->value))

    @foreach (\App\Enums\CheckGroup::cases() as $group)
        @continue($groups->get($group->value) === null)

        <x-filament::section wire:key="group-{{ $group->value }}">
            <h2 class="mb-2 text-base font-semibold text-gray-950 dark:text-white">{{ $group->label() }}</h2>

            <div class="overflow-x-auto">
                <table class="w-full text-start text-sm divide-y divide-gray-200 dark:divide-white/10" data-group="{{ $group->value }}">
                    <caption class="sr-only">{{ __('system.table_caption', ['group' => $group->label()]) }}</caption>
                    <thead>
                        <tr class="text-start font-medium text-gray-950 dark:text-white">
                            <th scope="col" class="px-3 py-2 text-start">{{ __('system.columns.status') }}</th>
                            <th scope="col" class="px-3 py-2 text-start">{{ __('system.columns.check') }}</th>
                            <th scope="col" class="px-3 py-2 text-start">{{ __('system.columns.value') }}</th>
                            <th scope="col" class="px-3 py-2 text-start">{{ __('system.columns.hint') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($groups->get($group->value) as $result)
                            <tr wire:key="check-{{ $result->key }}" data-check="{{ $result->key }}">
                                <td class="min-w-28 px-3 py-2 whitespace-nowrap">
                                    <x-filament::badge :color="$result->status->color()">
                                        {{ $result->status->label() }}
                                    </x-filament::badge>
                                </td>
                                <td class="px-3 py-2">{{ $result->label }}</td>
                                <td class="px-3 py-2">{{ $result->value }}</td>
                                <td class="px-3 py-2 text-gray-500 dark:text-gray-400">
                                    {{ $result->hint }}
                                    @if ($result->fix?->allowed())
                                        <a href="{{ $result->fix->url() }}" class="block font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $result->fix->label() }}</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
