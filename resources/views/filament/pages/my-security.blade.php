<x-filament-panels::page>
    @if ($this->twoFactorOn())
        <x-filament::section :heading="__('security.page.two_factor')">
            <p data-two-factor-state>{{ $this->state() }}</p>
            <p class="mt-2 text-sm text-gray-500">{{ __('security.page.two_factor_hint') }}</p>
        </x-filament::section>
    @endif

    @php($lines = $this->recentSignIns())
    @if ($lines->isNotEmpty())
        <x-filament::section :heading="__('security.page.recent')">
            <div class="overflow-x-auto">
                <table class="w-full text-start text-sm">
                    <thead>
                        <tr>
                            <th class="p-1 text-start">{{ __('security.journal.time') }}</th>
                            <th class="p-1 text-start">{{ __('security.journal.result') }}</th>
                            <th class="p-1 text-start">{{ __('security.journal.channel') }}</th>
                            <th class="p-1 text-start">{{ __('security.journal.ip') }}</th>
                            <th class="p-1 text-start">{{ __('security.journal.device') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($lines as $line)
                            <tr data-sign-in="{{ $line->id }}">
                                <td class="p-1">{{ $line->created_at->format('d.m.Y H:i') }}</td>
                                <td class="p-1">{{ $line->result->label() }}@if ($line->reason) ({{ $line->reason->label() }})@endif</td>
                                <td class="p-1">{{ $line->channel->label() }}</td>
                                <td class="p-1">{{ $line->ip }}</td>
                                <td class="p-1">
                                    {{ \App\Support\DeviceLabel::of($line->user_agent) }}
                                    @if ($line->id === $this->currentSignInId())
                                        <span class="font-medium" data-current-session>{{ __('security.journal.current') }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
