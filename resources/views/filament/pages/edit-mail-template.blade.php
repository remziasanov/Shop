<x-filament-panels::page>
    @if (! $this->isAdvertising())
        <x-filament::section>
            <p class="text-sm text-warning-600 dark:text-warning-400">{{ __('mail_templates.hints.no_advertising') }}</p>
        </x-filament::section>
    @endif

    @if ($this->fellBack())
        <x-filament::section>
            <p class="text-sm text-danger-600 dark:text-danger-400">{{ __('mail_templates.hints.fallback') }}</p>
        </x-filament::section>
    @endif

    @if ($this->templateKey()->isStatus())
        <label class="block text-sm">
            <span>{{ __('mail_templates.fields.status') }}</span>
            <select class="fi-select-input mt-1 block rounded-lg border-gray-300 dark:bg-gray-900"
                    onchange="window.location = this.value">
                @foreach ($this->statusOptions() as $value => $label)
                    <option value="{{ \App\Filament\Pages\EditMailTemplate::getUrl(['key' => $value]) }}" @selected($value === $this->key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
    @endif

    <div x-data="{
            field: null,
            insert(name) {
                const el = this.field;
                if (! el || el.disabled) return;
                const start = el.selectionStart ?? el.value.length;
                el.value = el.value.slice(0, start) + name + el.value.slice(el.selectionEnd ?? start);
                el.dispatchEvent(new Event('input', { bubbles: true }));
                el.focus();
                el.selectionStart = el.selectionEnd = start + name.length;
            },
        }"
         x-on:focusin="if (['TEXTAREA', 'INPUT'].includes($event.target.tagName)) field = $event.target">
        <div class="mb-4">
            <p class="text-sm font-medium">{{ __('mail_templates.fields.variables') }}</p>
            <div class="mt-2 flex flex-wrap gap-2">
                @foreach ($this->variables() as $name => $description)
                    <x-filament::button color="gray" size="sm" type="button" x-on:click="insert('{{ '{'.$name.'}' }}')" :tooltip="$description">
                        {{ '{'.$name.'}' }}
                    </x-filament::button>
                @endforeach
            </div>
            <ul class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                @foreach ($this->variables() as $name => $description)
                    <li>{{ '{'.$name.'}' }} — {{ $description }}</li>
                @endforeach
            </ul>
        </div>

        <form wire:submit="save">
            {{ $this->form }}
        </form>
    </div>
</x-filament-panels::page>
