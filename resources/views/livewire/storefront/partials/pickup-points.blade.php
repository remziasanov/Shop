{{-- PP-07, PP-08: the points of the chosen service in the chosen city; the map is optional. --}}
<div class="space-y-3 rounded-tile border border-line bg-surface-2 p-3" data-pickup wire:key="pickup-{{ $pickup['method'] }}">
    @if ($pickup['waiting'])
        <p class="text-sm text-ink-mid">{{ __('delivery.pickup.choose_city') }}</p>
    @elseif ($pickup['chosen'] !== null)
        <div class="flex flex-wrap items-start justify-between gap-2" data-pickup-chosen>
            <div class="min-w-0">
                <p class="text-sm font-medium">{{ __('delivery.pickup.chosen', ['name' => $pickup['chosen']->name]) }}</p>
                <p class="text-sm text-ink-mid">{{ $pickup['chosen']->city }}, {{ $pickup['chosen']->address }}</p>
                @if ($pickup['chosen']->work_time)
                    <p class="text-xs text-muted">{{ $pickup['chosen']->work_time }}</p>
                @endif
            </div>
            <button type="button" wire:click="changePickupPoint" class="min-h-11 flex-none rounded-btn border border-line-strong px-4 text-sm font-medium focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('delivery.pickup.change') }}</button>
        </div>
    @else
        <div>
            <label for="co-point-search" class="mb-1 block text-sm font-medium">{{ __('delivery.pickup.search') }}</label>
            <input id="co-point-search" type="search" wire:model.live.debounce.400ms="pointSearch" x-on:keydown.enter.prevent="" maxlength="100" autocomplete="off" class="min-h-11 w-full rounded-btn border border-line-strong px-3 py-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
        </div>
        @if ($pickup['mapOffered'])
            @if ($pickup['map'] === null)
                <button type="button" wire:click="openPickupMap" class="min-h-11 rounded-btn border border-line-strong px-4 text-sm font-medium focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-pickup-map-open>{{ __('delivery.pickup.show_map') }}</button>
            @else
                <div class="space-y-2" wire:key="pickup-map" wire:ignore x-data="pickupMap" data-script="{{ $pickup['map']['script'] }}" data-points="{{ $pickup['map']['points'] }}" data-pickup-map>
                    <button type="button" wire:click="closePickupMap" class="min-h-11 rounded-btn border border-line-strong px-4 text-sm font-medium focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('delivery.pickup.close_map') }}</button>
                    <p class="hidden text-sm text-warn-ink" role="status" data-map-error>{{ __('delivery.pickup.map_unavailable') }}</p>
                    <div class="h-[60vh] max-h-[28rem] w-full overflow-hidden rounded-tile border border-line" data-map-canvas></div>
                </div>
            @endif
        @endif
        <fieldset class="max-h-96 space-y-2 overflow-y-auto">
            <legend class="sr-only">{{ __('delivery.pickup.list') }}</legend>
            @forelse ($pickup['points'] as $row)
                @php($point = $row['point'])
                <label wire:key="point-{{ $point->id }}" class="flex min-h-11 cursor-pointer items-start gap-3 rounded-tile border border-line bg-surface p-3 has-[:checked]:border-primary" data-pickup-point="{{ $point->id }}">
                    <input type="radio" name="pickup_point" value="{{ $point->id }}" wire:model.live="pickupPointId" @disabled($row['unfit'] !== null) class="mt-1 h-4 w-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                    <span class="min-w-0 flex-1 text-sm">
                        <span class="block font-medium">{{ $point->name }}</span>
                        <span class="block text-ink-mid">{{ $point->address }}</span>
                        @if ($point->work_time)
                            <span class="block text-xs text-muted">{{ $point->work_time }}</span>
                        @endif
                        @if ($point->type === \App\Enums\PickupPointType::Locker)
                            <span class="mr-2 text-xs text-muted">{{ __('delivery.pickup.locker') }}</span>
                        @endif
                        @if ($point->card)
                            <span class="text-xs text-muted">{{ __('delivery.pickup.card') }}</span>
                        @endif
                        @if ($row['unfit'] !== null)
                            <span class="block text-xs text-warn-ink">{{ $row['unfit'] }}</span>
                        @endif
                    </span>
                </label>
            @empty
                <p class="text-sm text-ink-mid">{{ __('delivery.pickup.nothing') }}</p>
            @endforelse
        </fieldset>
        @if ($pickup['more'])
            <button type="button" wire:click="showMorePoints" class="min-h-11 rounded-btn border border-line-strong px-4 text-sm font-medium focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('delivery.pickup.more') }}</button>
        @endif
    @endif
    @error('pickupPointId')
        <p class="text-sm text-danger" data-field-error data-announce-change="{{ __('a11y.announce.form') }}">{{ $message }}</p>
    @enderror
</div>
