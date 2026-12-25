<div class="space-y-4 text-sm">
    @foreach ($errors as $error)
        <p class="text-danger-600 dark:text-danger-400">{{ $error }}</p>
    @endforeach

    @if ($html !== null)
        <div>
            <p class="mb-2 font-medium">{{ __('mailings.preview.subject', ['subject' => $subject]) }}</p>
            <iframe sandbox="" title="{{ __('mailings.actions.preview') }}" srcdoc="{{ $html }}" class="w-full rounded-lg border border-gray-200 bg-white dark:border-gray-700" style="height: 32rem"></iframe>
        </div>
    @endif

    @if ($telegram !== null)
        <div>
            <p class="mb-2 font-medium">{{ __('mailings.preview.telegram') }}</p>
            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700" style="white-space: pre-wrap">{{ html_entity_decode(strip_tags($telegram), ENT_QUOTES | ENT_HTML5, 'UTF-8') }}</div>
        </div>
    @endif
</div>
