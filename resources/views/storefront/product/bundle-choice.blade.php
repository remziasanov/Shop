{{-- BN-62: the variants of one choosable row, rendered on the server; Alpine only remembers the ids for the buy components. $choice: array{product: int, name: string, caption: string, options: list<array{id: int, label: string, available: bool}>, selected: int|null}. Theme tokens only. --}}
<fieldset class="mt-2 min-w-0" data-bundle-choice="{{ $choice['product'] }}" data-bundle-name="{{ $choice['name'] }}" x-data x-init="$store.bundleChoice.read($el, {{ $choice['product'] }})" @change="$store.bundleChoice.set({{ $choice['product'] }}, $event.target.value)">
    <legend class="text-sm font-medium">{{ $choice['caption'] }}</legend>
    @if (count($choice['options']) <= 8)
        <div class="mt-1 flex flex-wrap gap-2">
            @foreach ($choice['options'] as $option)
                <label class="relative flex min-h-11 min-w-11 items-center rounded-btn border border-line-strong px-3 py-2 text-sm has-[:checked]:border-primary has-[:checked]:ring-1 has-[:checked]:ring-primary has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-primary {{ $option['available'] ? 'cursor-pointer' : 'cursor-not-allowed bg-surface-3 text-muted' }}">
                    <input type="radio" name="bundle-choice-{{ $choice['product'] }}" value="{{ $option['id'] }}" data-label="{{ $option['label'] }}" class="sr-only" @checked($choice['selected'] === $option['id']) @disabled(! $option['available'])>
                    <span class="break-words">{{ $option['label'] }}@unless ($option['available']) · {{ __('bundles.choice.out') }}@endunless</span>
                </label>
            @endforeach
        </div>
    @else
        <select name="bundle-choice-{{ $choice['product'] }}" aria-label="{{ $choice['caption'] }}" class="mt-1 min-h-11 w-full rounded-btn border border-line-strong bg-surface px-3 py-2 text-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
            <option value="">{{ __('bundles.choice.placeholder') }}</option>
            @foreach ($choice['options'] as $option)
                <option value="{{ $option['id'] }}" data-label="{{ $option['label'] }}" @selected($choice['selected'] === $option['id']) @disabled(! $option['available'])>{{ $option['label'] }}@unless ($option['available']) · {{ __('bundles.choice.out') }}@endunless</option>
            @endforeach
        </select>
    @endif
</fieldset>
