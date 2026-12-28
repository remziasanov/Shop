<div class="mb-4 rounded-lg border border-warning-500 bg-warning-50 p-3 text-sm text-warning-700 dark:bg-warning-950 dark:text-warning-300" data-two-factor-grace role="status">
    {{ __('security.grace.banner', ['days' => $days]) }}
    <a href="{{ $url }}" class="font-medium underline">{{ __('security.grace.link') }}</a>
</div>
