{{-- CK-02, CK-05, CK-07: the three categories. $choice: the stored choice or null (nothing pre-ticked); $withCookies:
     the list of cookies of every category (the settings page). --}}
@php($legal = app(\App\Settings\LegalSettings::class))
<ul class="space-y-3">
    @foreach (\App\Enums\CookieCategory::cases() as $category)
        @php($necessary = $category === \App\Enums\CookieCategory::Necessary)
        <li class="rounded-card border border-line p-3">
            <label class="flex min-h-11 items-center gap-3 text-sm font-semibold text-ink">
                <input type="checkbox" class="h-5 w-5 accent-primary" @if ($necessary) checked disabled @else name="{{ $category->value }}" value="1" @checked($choice?->allows($category) ?? false) @endif>
                <span>{{ $category->label() }}</span>
            </label>
            <p class="text-sm text-ink-soft">{{ $category->description($legal) }}</p>
            @if ($withCookies)
                <ul class="mt-2 space-y-1 text-xs text-ink-mid" data-cookie-list="{{ $category->value }}">
                    @foreach (app(\App\Services\Consent\CookieRegistry::class)->inCategory($category) as $row)
                        <li><span class="break-all font-medium">{{ $row['name'] }}</span> — {{ $row['description'] }}</li>
                    @endforeach
                </ul>
            @endif
        </li>
    @endforeach
</ul>
