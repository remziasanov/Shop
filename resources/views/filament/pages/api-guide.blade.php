<x-filament-panels::page>
    @php($limits = $this->limits())

    <x-filament::section :heading="__('integrations.api.guide.start')">
        <p>{{ __('integrations.api.guide.intro') }}</p>
        <p><strong>{{ __('integrations.api.guide.base_url') }}</strong> <code style="word-break: break-all">{{ $this->baseUrl() }}</code></p>
        <p>{{ __('integrations.api.guide.authorization') }} <code>Authorization: Bearer {{ \App\Filament\Resources\Api\ApiTokens\Pages\ApiConnectGuide::PLACEHOLDER }}</code></p>
        <p>{{ __('integrations.api.guide.idempotency', ['max' => $limits['key']]) }}</p>
        <p>{{ __('integrations.api.guide.prices') }}</p>
        <p>{{ __('integrations.api.guide.errors') }}</p>
    </x-filament::section>

    <x-filament::section :heading="__('integrations.api.guide.limits_title')">
        <ul style="list-style: disc; padding-left: 1.25rem">
            <li>{{ __('integrations.api.guide.limit_rate', ['read' => $limits['read'], 'write' => $limits['write']]) }}</li>
            <li>{{ __('integrations.api.guide.limit_write', ['rows' => $limits['rows'], 'kb' => $limits['body_kb'], 'seconds' => $limits['seconds']]) }}</li>
            <li>{{ __('integrations.api.guide.limit_failures', ['failures' => $limits['failures'], 'minutes' => $limits['block_minutes']]) }}</li>
        </ul>
    </x-filament::section>

    @foreach ($this->examples() as $example)
        <x-filament::section :heading="$example['title']">
            <pre style="white-space: pre-wrap; word-break: break-all"><code>{{ $example['curl'] }}</code></pre>
        </x-filament::section>
    @endforeach

    <x-filament::section :heading="__('integrations.api.guide.openapi_title')">
        <p>{{ __('integrations.api.guide.openapi') }} <code>docs/api/openapi.yaml</code></p>
    </x-filament::section>
</x-filament-panels::page>
