{{-- QO-02…QO-07: theme tokens only; on a phone the result table is a stack of cards. --}}
<div x-data x-on:quick-order-parsed="$nextTick(() => $refs.results?.focus())" x-on:quick-order-invalid="$nextTick(() => $refs.list.focus())">
    @php($focus = 'focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary')
    @php($secondary = 'inline-flex min-h-11 items-center rounded-btn border border-line-strong px-4 py-2 text-sm font-medium hover:bg-surface-2 '.$focus)

    <form wire:submit="parse" class="space-y-2" novalidate>
        <label for="qo-list" class="block text-sm font-medium">{{ __('b2b.quick.list_label') }}</label>
        <textarea id="qo-list" x-ref="list" rows="8" wire:model="list" spellcheck="false" autocomplete="off"
                  @error('list') aria-invalid="true" @enderror aria-describedby="qo-list-hint @error('list') qo-list-error @enderror"
                  class="w-full rounded-btn border border-line-strong px-3 py-2 font-mono text-sm aria-invalid:border-danger-solid {{ $focus }}"></textarea>
        <p id="qo-list-hint" class="text-xs text-muted">{{ __('b2b.quick.list_hint', ['count' => $maxLines]) }}</p>
        @error('list')
            <p id="qo-list-error" role="alert" class="text-sm text-danger">{{ $message }}</p>
        @enderror
        <button type="submit" @if ($preview === null) data-tg-main @endif @disabled($adding) wire:loading.attr="aria-busy" wire:target="parse"
                class="inline-flex min-h-11 items-center rounded-btn bg-primary px-6 py-2 font-medium text-on-primary hover:opacity-90 disabled:opacity-60 {{ $focus }} focus-visible:outline-offset-2">{{ __('b2b.quick.check') }}</button>
    </form>

    <fieldset class="mt-6 rounded-card border border-line p-4">
        <legend class="px-1 text-sm font-semibold">{{ __('b2b.quick.row_form') }}</legend>
        <div class="flex flex-wrap items-end gap-3">
            <div class="min-w-0 flex-1 basis-56">
                <label for="qo-lookup" class="mb-1 block text-sm font-medium">{{ __('b2b.quick.lookup') }}</label>
                <input id="qo-lookup" type="search" autocomplete="off" wire:model.live.debounce.400ms="lookup" x-on:keydown.enter.prevent="$wire.appendLine()"
                       class="w-full rounded-btn border border-line-strong px-3 py-2 {{ $focus }}">
            </div>
            <div>
                <label for="qo-lookup-qty" class="mb-1 block text-sm font-medium">{{ __('b2b.quick.columns.qty') }}</label>
                <input id="qo-lookup-qty" type="number" inputmode="numeric" min="1" wire:model="lookupQty" x-on:keydown.enter.prevent="$wire.appendLine()"
                       class="w-24 rounded-btn border border-line-strong px-3 py-2 {{ $focus }}">
            </div>
            <button type="button" wire:click="appendLine" class="{{ $secondary }}">{{ __('b2b.quick.append') }}</button>
        </div>
        <p class="sr-only" role="status">{{ $suggestions !== [] ? __('b2b.quick.suggestions_count', ['count' => count($suggestions)]) : '' }}</p>
        @if ($suggestions !== [])
            <ul class="mt-2 divide-y divide-line rounded-btn border border-line" aria-label="{{ __('b2b.quick.suggestions') }}">
                @foreach ($suggestions as $i => $suggestion)
                    <li wire:key="hint-{{ $i }}-{{ $suggestion['sku'] }}">
                        <button type="button" wire:click="appendLine({{ $i }})" class="block min-h-11 w-full px-3 py-2 text-left text-sm hover:bg-surface-2 {{ $focus }}">
                            <span class="font-mono">{{ $suggestion['sku'] }}</span> — {{ $suggestion['name'] }}
                        </button>
                    </li>
                @endforeach
            </ul>
        @endif
    </fieldset>

    @error('upload')
        <p role="alert" class="mt-4 rounded-btn border border-danger-line bg-danger-wash px-3 py-2 text-sm text-danger-ink">{{ $message }}</p>
    @enderror
    @error('cart')
        <p role="alert" class="mt-4 rounded-btn border border-danger-line bg-danger-wash px-3 py-2 text-sm text-danger-ink">{{ $message }}</p>
    @enderror

    @if ($uploadId !== null)
        <div wire:poll.2s="checkUpload" class="mt-4 rounded-card border border-line p-4" data-quick-order-progress>
            <p role="status">{{ __('b2b.quick.processing', ['done' => $uploadDone, 'total' => $uploadTotal]) }}</p>
            <progress class="mt-2 w-full accent-primary" max="{{ max(1, $uploadTotal) }}" value="{{ $uploadDone }}" aria-label="{{ __('b2b.quick.progress') }}"></progress>
        </div>
    @endif

    @if ($adding)
        <div class="mt-4 rounded-card border border-line p-4" data-quick-order-adding>
            <p role="status">{{ __('b2b.quick.adding', ['done' => $added, 'total' => $toAdd]) }}</p>
            <progress class="mt-2 w-full accent-primary" max="{{ max(1, $toAdd) }}" value="{{ $added }}" aria-label="{{ __('b2b.quick.progress') }}"></progress>
            <span wire:key="qo-step-{{ $step }}" x-init="$wire.addStep()"></span>
        </div>
    @endif

    @if ($notice !== null)
        <p role="status" class="mt-4 rounded-card border border-success-line bg-success-wash p-4 text-success-deep" data-quick-order-added>
            {{ $notice }} <a href="{{ route('cart') }}" class="font-medium underline {{ $focus }}">{{ __('b2b.quick.to_cart') }}</a>
        </p>
    @endif

    @if ($preview !== null)
        <section class="mt-8" aria-labelledby="qo-results">
            <h2 id="qo-results" x-ref="results" tabindex="-1" class="text-xl font-semibold {{ $focus }}">{{ __('b2b.quick.results') }}</h2>
            <p class="mt-1 text-sm" data-quick-order-summary data-announce-change="{{ __('b2b.quick.results') }}">
                {{ __('b2b.quick.summary', ['found' => $preview->found(), 'total' => count($preview->lines)]) }}@if ($preview->showsPrices){{ __('b2b.quick.summary_sum', ['sum' => $total]) }}@endif
            </p>

            <div class="mt-3 flex flex-wrap gap-2" role="group" aria-label="{{ __('b2b.quick.filter') }}">
                @foreach ($counts as $value => $count)
                    <button type="button" wire:click="setTab('{{ $value }}')" aria-pressed="{{ $activeTab === $value ? 'true' : 'false' }}"
                            class="{{ $secondary }} aria-pressed:border-primary aria-pressed:bg-surface-3">{{ __('b2b.quick.tabs.'.$value) }} ({{ $count }})</button>
                @endforeach
            </div>

            @if ($lines === [])
                <p class="mt-4 text-sm text-muted">{{ __('b2b.quick.tab_empty') }}</p>
            @else
                <table class="mt-4 w-full border-collapse text-sm max-md:block" role="table">
                    <caption class="sr-only">{{ __('b2b.quick.tabs.'.$activeTab) }}</caption>
                    <thead class="max-md:sr-only" role="rowgroup">
                        <tr role="row" class="border-b border-line text-left">
                            @foreach (['sku', 'name', 'price', 'qty', 'sum', 'availability', 'notes'] as $column)
                                <th scope="col" role="columnheader" class="px-2 py-2 font-medium">{{ __('b2b.quick.columns.'.$column) }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="max-md:block max-md:space-y-3" role="rowgroup">
                        @foreach ($lines as $line)
                            <tr role="row" wire:key="line-{{ $line->index }}-{{ $line->sku }}" data-quick-order-line="{{ $line->status->value }}"
                                class="border-b border-line align-top max-md:block max-md:rounded-card max-md:border max-md:p-3">
                                @php($cell = 'px-2 py-2 max-md:flex max-md:justify-between max-md:gap-3 max-md:px-0 max-md:py-1')
                                @php($label = 'text-muted md:hidden')
                                <td role="cell" class="{{ $cell }} font-mono break-all"><span class="{{ $label }} font-body" aria-hidden="true">{{ __('b2b.quick.columns.sku') }}</span>{{ $line->sku }}</td>
                                <td role="cell" class="{{ $cell }}"><span class="{{ $label }}" aria-hidden="true">{{ __('b2b.quick.columns.name') }}</span>
                                    <span>
                                        @if ($line->url !== null)
                                            <a href="{{ $line->url }}" class="font-medium hover:text-primary {{ $focus }}">{{ $line->name }}</a>
                                            @if ($line->variantLabel !== null)<span class="block text-ink-mid">{{ $line->variantLabel }}</span>@endif
                                            @if ($line->age !== null)<span class="block text-ink-mid">{{ $line->age }}+</span>@endif
                                        @else
                                            —
                                        @endif
                                    </span>
                                </td>
                                <td role="cell" class="{{ $cell }}"><span class="{{ $label }}" aria-hidden="true">{{ __('b2b.quick.columns.price') }}</span>
                                    <span data-line-price>{{ $line->price !== null ? \App\Support\Money::format($line->price) : ($line->product !== null && ! $preview->showsPrices ? __('b2b.quick.price_hidden') : ($line->product?->price_on_request ? __('storefront.product.price_on_request') : '—')) }}</span></td>
                                <td role="cell" class="{{ $cell }}"><span class="{{ $label }}" aria-hidden="true">{{ __('b2b.quick.columns.qty') }}</span>
                                    @if ($line->editable)
                                        <span>
                                            <label for="qo-qty-{{ $line->index }}" class="sr-only">{{ __('b2b.quick.qty_of', ['sku' => $line->sku]) }}</label>
                                            <input id="qo-qty-{{ $line->index }}" type="number" inputmode="numeric" min="1" value="{{ $line->hideQty ? '' : $line->qty }}" @disabled($adding)
                                                   @if ($line->hideQty) placeholder="{{ __('b2b.quick.all') }}" @endif
                                                   x-on:change="$wire.setQty({{ $line->index }}, $el.value)"
                                                   class="w-20 rounded-btn border border-line-strong px-2 py-2 text-center {{ $focus }}">
                                            <span class="text-muted">{{ $line->unit }}</span>
                                        </span>
                                    @else
                                        <span>{{ $line->requested ?? 1 }}</span>
                                    @endif
                                </td>
                                <td role="cell" class="{{ $cell }}"><span class="{{ $label }}" aria-hidden="true">{{ __('b2b.quick.columns.sum') }}</span>
                                    <span data-line-sum>{{ $line->sum !== null ? \App\Support\Money::format($line->sum) : '—' }}</span></td>
                                <td role="cell" class="{{ $cell }}"><span class="{{ $label }}" aria-hidden="true">{{ __('b2b.quick.columns.availability') }}</span>
                                    <span>{{ $line->availability ?? '—' }}</span></td>
                                <td role="cell" class="{{ $cell }}"><span class="{{ $label }}" aria-hidden="true">{{ __('b2b.quick.columns.notes') }}</span>
                                    <span>
                                        @foreach ($line->notes as $note)
                                            <span class="block">{{ $note }}</span>
                                        @endforeach
                                        @if ($line->takeAll)
                                            <button type="button" wire:click="takeAll({{ $line->index }})" class="{{ $secondary }} mt-1">{{ __('b2b.quick.take_all') }}<span class="sr-only"> {{ $line->sku }}</span></button>
                                        @endif
                                    </span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($counts[$activeTab] > count($lines))
                    <button type="button" wire:click="showMore" class="{{ $secondary }} mt-3">{{ __('b2b.quick.more') }}</button>
                @endif
            @endif

            <div class="mt-4 flex flex-wrap gap-3">
                <button type="button" wire:click="add" data-quick-order-add data-tg-main @disabled($adding || $counts['ready'] === 0) wire:loading.attr="aria-busy" wire:target="add"
                        class="inline-flex min-h-11 items-center rounded-btn bg-primary px-6 py-2 font-medium text-on-primary hover:opacity-90 disabled:opacity-60 {{ $focus }} focus-visible:outline-offset-2">{{ __('b2b.quick.add') }}</button>
                @if ($counts['not_found'] > 0)
                    <button type="button" wire:click="downloadNotFound" class="{{ $secondary }}">{{ __('b2b.quick.download') }}</button>
                @endif
            </div>
        </section>
    @endif
</div>
