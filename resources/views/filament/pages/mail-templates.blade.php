<x-filament-panels::page>
    @foreach ($this->groups() as $group => $rows)
        <x-filament::section :heading="__('mail_templates.groups.'.$group)">
            <ul class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($rows as $row)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-3">
                        <a class="fi-link text-primary-600 dark:text-primary-400"
                           href="{{ \App\Filament\Pages\EditMailTemplate::getUrl(['key' => $row['key']]) }}">{{ $row['label'] }}</a>
                        @if ($row['changed'] !== null)
                            <x-filament::badge color="warning">{{ __('mail_templates.changed', ['date' => $row['changed']]) }}</x-filament::badge>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
