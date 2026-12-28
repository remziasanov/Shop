{{-- AX-14: the pairs of the active theme below the threshold, with the advice to switch «Повышенный контраст» on. --}}
@if ($failures === [])
    <p class="text-sm">{{ __('themes.a11y.contrast_ok') }}</p>
@else
    <div class="text-sm">
        <p>{{ __($enabled ? 'themes.a11y.contrast_fixed' : 'themes.a11y.contrast_advice') }}</p>
        <ul class="mt-1 list-disc pl-5">
            @foreach ($failures as $failure)
                <li>{{ __('themes.admin.contrast_pairs.'.$failure['pair']) }} — {{ number_format($failure['ratio'], 2, ',', '') }}:1</li>
            @endforeach
        </ul>
    </div>
@endif
