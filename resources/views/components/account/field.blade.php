{{-- Labelled field of a server-rendered account form (NF-31: label, aria-invalid, hint linked by aria-describedby). The error stands under the field (MB-06) and is also listed above the form (x-account.errors). --}}
@props(['name', 'label', 'prefix' => 'a', 'type' => 'text', 'required' => true, 'hint' => null, 'value' => null, 'form' => null])
{{-- `form` scopes old input and errors to one of several forms on a page (hidden `_form` field): the others keep their stored values. --}}
@php($id = $prefix.'-'.$name)
@php($active = $form === null || old('_form') === $form)
@php($hasError = $active && $errors->has($name))
@php($describedBy = trim(($hint ? $id.'-hint ' : '').($hasError ? $id.'-error' : '')))
@php($inputClass = 'w-full rounded-btn border border-line-strong py-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary aria-invalid:border-danger-solid')
<div>
    <label for="{{ $id }}" class="mb-1 block text-sm font-medium">
        {{ $label }}
        @if ($required)
            <span class="text-danger" aria-hidden="true">*</span>
        @endif
    </label>
    @if ($type === 'password')
        {{-- «Показать пароль»: the field is rendered as a password, Alpine only switches its type. Without JavaScript the
             button stays hidden (x-cloak) and the field works as before. The label says what a click does (no
             aria-pressed: "Скрыть пароль, нажата" would contradict itself). On submit the field goes back to a password,
             so password managers see it and browsers do not keep the value in text autofill. --}}
        <div class="relative" x-data="{ shown: false }"
             x-init="$el.closest('form')?.addEventListener('submit', () => { shown = false; $refs.input.type = 'password'; })">
            <input id="{{ $id }}" name="{{ $name }}" type="password" x-ref="input" x-bind:type="shown ? 'text' : 'password'"
                   @if ($required) required aria-required="true" @endif
                   @if ($hasError) aria-invalid="true" @endif @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
                   {{ $attributes->merge(['class' => $inputClass.' pl-3 pr-11']) }}>
            <button type="button" x-cloak x-on:click="shown = ! shown" aria-controls="{{ $id }}"
                    x-bind:aria-label="shown ? @js(__('account.fields.hide_password')) : @js(__('account.fields.show_password'))"
                    x-bind:title="shown ? @js(__('account.fields.hide_password')) : @js(__('account.fields.show_password'))"
                    class="absolute inset-y-0 right-0 flex w-11 items-center justify-center rounded-r-btn text-muted hover:text-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                    data-password-toggle>
                <svg x-show="! shown" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M2.5 12S6 5 12 5s9.5 7 9.5 7-3.5 7-9.5 7-9.5-7-9.5-7z"/><path stroke-linecap="round" stroke-linejoin="round" d="M12 15a3 3 0 100-6 3 3 0 000 6z"/></svg>
                <svg x-show="shown" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 3l18 18M10.6 5.1A10 10 0 0112 5c6 0 9.5 7 9.5 7a17 17 0 01-3.2 4.2M6.6 6.6C3.9 8.4 2.5 12 2.5 12S6 19 12 19a9.6 9.6 0 005.4-1.6M9.9 9.9a3 3 0 004.2 4.2"/></svg>
            </button>
        </div>
    @else
        <input id="{{ $id }}" name="{{ $name }}" type="{{ $type }}" value="{{ $active ? old($name, $value) : $value }}"
               @if ($required) required aria-required="true" @endif
               @if ($hasError) aria-invalid="true" @endif @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
               {{ $attributes->merge(['class' => $inputClass.' px-3']) }}>
    @endif
    @if ($hint)
        <p id="{{ $id }}-hint" class="mt-1 text-xs text-muted">{{ $hint }}</p>
    @endif
    {{-- MB-06: the error stands under its field (the list above the form stays for screen readers and the page scrolls to the first field with an error). --}}
    @if ($hasError)
        <p id="{{ $id }}-error" class="mt-1 text-sm text-danger" data-field-error-text>{{ $errors->first($name) }}</p>
    @endif
</div>
