@props(['warning' => null, 'codes' => [], 'sizes' => [], 'defaultSize' => 1024])

<div x-data="{ target: 'site', size: '{{ $defaultSize }}' }" style="display: flex; flex-direction: column; gap: 1rem; align-items: center;">
    @if ($warning !== null)
        <p role="alert" style="width: 100%;" class="text-sm font-medium text-danger-600 dark:text-danger-400">
            {{ __('promo_qr.warning', ['reason' => $warning]) }}
        </p>
    @endif

    @if (count($codes) > 1)
        <div style="display: flex; gap: .5rem;">
            @foreach ($codes as $code)
                <x-filament::button size="sm" color="gray" x-on:click="target = '{{ $code['target'] }}'" x-bind:aria-pressed="target === '{{ $code['target'] }}'" x-bind:style="target === '{{ $code['target'] }}' ? 'font-weight: 700; text-decoration: underline' : ''">
                    {{ $code['label'] }}
                </x-filament::button>
            @endforeach
        </div>
    @endif

    @foreach ($codes as $code)
        <div x-show="target === '{{ $code['target'] }}'" @if (! $loop->first) x-cloak @endif style="display: flex; flex-direction: column; gap: 1rem; align-items: center; width: 100%;">
            <img src="{{ $code['preview'] }}" alt="{{ __('promo_qr.preview_alt', ['url' => $code['url']]) }}" width="256" height="256" style="background: #fff; max-width: 100%;">

            <p class="text-sm text-gray-950 dark:text-white" style="text-align: center; word-break: break-all;">
                <span class="text-gray-500 dark:text-gray-400">{{ __('promo_qr.address') }}:</span>
                {{ $code['url'] }}
            </p>

            <div style="display: flex; flex-wrap: wrap; gap: .5rem; justify-content: center;">
                <x-filament::button tag="a" :href="$code['png'][$defaultSize]" x-bind:href="{{ Js::from($code['png']) }}[size]" icon="heroicon-o-arrow-down-tray">
                    {{ __('promo_qr.download_png') }}
                </x-filament::button>
                <x-filament::button tag="a" :href="$code['svg']" color="gray" icon="heroicon-o-arrow-down-tray">
                    {{ __('promo_qr.download_svg') }}
                </x-filament::button>
            </div>
        </div>
    @endforeach

    <label class="text-sm text-gray-950 dark:text-white" style="display: flex; gap: .5rem; align-items: center;">
        {{ __('promo_qr.size') }}
        <x-filament::input.wrapper>
            <x-filament::input.select x-model="size">
                @foreach ($sizes as $size)
                    <option value="{{ $size }}" @selected($size === $defaultSize)>{{ __('promo_qr.size_option', ['size' => $size]) }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
    </label>
</div>
