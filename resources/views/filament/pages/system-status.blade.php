<x-filament-panels::page>
    @if (app(\App\Services\System\Heartbeat::class)->isStale(5))
        <x-filament::section>
            @include('filament.partials.cron-warning')
        </x-filament::section>
    @endif

    <x-filament::section>
        <div class="overflow-x-auto">
            <table class="w-full text-start text-sm divide-y divide-gray-200 dark:divide-white/10">
                <thead>
                    <tr class="text-start font-medium text-gray-950 dark:text-white">
                        <th class="px-3 py-2 text-start">{{ __('system.columns.status') }}</th>
                        <th class="px-3 py-2 text-start">{{ __('system.columns.check') }}</th>
                        <th class="px-3 py-2 text-start">{{ __('system.columns.value') }}</th>
                        <th class="px-3 py-2 text-start">{{ __('system.columns.hint') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($this->getResults() as $result)
                        <tr wire:key="check-{{ $result->key }}">
                            <td class="px-3 py-2 whitespace-nowrap">
                                <x-filament::badge :color="$result->status->color()">
                                    {{ $result->status->label() }}
                                </x-filament::badge>
                            </td>
                            <td class="px-3 py-2">{{ $result->label }}</td>
                            <td class="px-3 py-2">{{ $result->value }}</td>
                            <td class="px-3 py-2 text-gray-500 dark:text-gray-400">
                                {{ $result->hint }}
                                @if ($result->key === 'order_notifications' && $result->hint !== null && \App\Filament\Pages\Settings\ManageNotificationSettings::canAccess())
                                    <a href="{{ \App\Filament\Pages\Settings\ManageNotificationSettings::getUrl() }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ __('help.doctor.open') }}</a>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
