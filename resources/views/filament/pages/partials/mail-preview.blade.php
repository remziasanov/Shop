@if ($errors_ !== [])
    <ul class="text-sm text-danger-600 dark:text-danger-400">
        @foreach ($errors_ as $error)
            <li>{{ $error }}</li>
        @endforeach
    </ul>
@else
    <p class="text-sm"><strong>{{ __('mail_templates.fields.subject') }}:</strong> {{ $subject }}</p>
    {{-- Sandboxed without scripts: the letter is shown, never executed. --}}
    <iframe sandbox="" class="w-full rounded-lg border border-gray-200 bg-white dark:border-white/10" style="height: 70vh"
            srcdoc="{{ $html }}"></iframe>
@endif
