<div class="space-y-2 text-sm">
    <p>{{ __('mailings.start.recipients', ['count' => $summary['recipients'], 'audience' => $summary['audience'], 'without' => $summary['without_consent']]) }}</p>
    @foreach ($summary['channels'] as $channel => $count)
        <p>{{ __('mailings.start.channel', ['channel' => \App\Enums\MarketingChannel::from($channel)->label(), 'count' => $count]) }}</p>
    @endforeach
    @if ($summary['recent'] > 0)
        <p>{{ __('mailings.start.recent', ['count' => $summary['recent']]) }}</p>
    @endif
    @if (($summary['channels'][\App\Enums\MarketingChannel::Email->value] ?? 0) > 0)
        <p>{{ __('mailings.start.estimate', ['hour' => $perHour, 'day' => $perDay, 'time' => $estimate]) }}</p>
    @endif
    @foreach ($warnings as $warning)
        <p class="text-warning-600 dark:text-warning-400">{{ $warning }}</p>
    @endforeach
    @foreach ($problems as $problem)
        <p class="text-danger-600 dark:text-danger-400">{{ $problem }}</p>
    @endforeach
</div>
