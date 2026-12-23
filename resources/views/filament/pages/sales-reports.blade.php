@php
    use App\Services\Reports\ReportFormat;
    use App\Services\Reports\ReportPeriod;
    use App\Services\Reports\SalesReportQuery;

    $cell = 'px-3 py-2';
    $right = 'px-3 py-2 text-end whitespace-nowrap';
    $head = 'px-3 py-2 text-start font-medium';
    $headRight = 'px-3 py-2 text-end font-medium';
    $marginOf = fn (array $m): int => $m['costed'] - $m['cost'];
@endphp

<x-filament-panels::page>
    @if ($zone !== null)
        <x-filament::section>
            <p>{{ __('reports.state.zone', ['stored' => $zone, 'current' => config('app.timezone')]) }}</p>
            <div style="margin-top: .75rem">{{ $this->rebuildAction }}</div>
        </x-filament::section>
    @endif

    <x-filament::section>
        <div style="display: flex; flex-wrap: wrap; gap: 1rem; align-items: end">
            <label>
                <span class="text-sm">{{ __('reports.filters.period') }}</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="period">
                        @foreach (ReportPeriod::PRESETS as $preset)
                            <option value="{{ $preset }}">{{ __('reports.presets.'.$preset) }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>

            @if ($range->preset === 'custom')
                @foreach (['from', 'to'] as $field)
                    <label>
                        <span class="text-sm">{{ __('reports.filters.'.$field) }}</span>
                        <x-filament::input.wrapper>
                            <x-filament::input type="date" wire:model.live="{{ $field }}" />
                        </x-filament::input.wrapper>
                    </label>
                @endforeach
            @endif

            <label>
                <span class="text-sm">{{ __('reports.filters.granularity') }}</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="granularity">
                        <option value="">{{ __('reports.granularity.auto') }}</option>
                        @foreach (ReportPeriod::GRANULARITIES as $option)
                            <option value="{{ $option }}">{{ __('reports.granularity.'.$option) }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>

            <label style="display: flex; gap: .5rem; align-items: center">
                <x-filament::input.checkbox wire:model.live="compare" />
                <span class="text-sm">{{ __('reports.filters.compare') }}</span>
            </label>
        </div>

        <div class="text-sm text-gray-500 dark:text-gray-400" style="margin-top: .75rem">
            {{ $range->from->format('d.m.Y') }} – {{ $range->to->format('d.m.Y') }}
            @if ($state['computed_at'] !== null)
                · {{ __('reports.state.as_of', ['time' => $state['computed_at']->format('d.m.Y H:i')]) }}
            @endif
            @if ($state['incomplete'])
                · <x-filament::badge color="warning" style="display: inline-flex">{{ __('reports.state.incomplete') }}</x-filament::badge>
            @endif
            @if ($state['pending'] > 1)
                · {{ __('reports.state.progress', ['done' => $state['total'] - $state['pending'], 'total' => $state['total']]) }}
            @endif
        </div>
    </x-filament::section>

    <x-filament::tabs>
        @foreach ($tabs as $name)
            <x-filament::tabs.item :active="$activeTab === $name" wire:click="$set('tab', '{{ $name }}')">
                {{ __('reports.tabs.'.$name) }}
            </x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    @if ($activeTab === 'overview')
        @php
            $tiles = [
                'revenue' => [$totals['revenue'], $previous['revenue'] ?? null, ReportFormat::money($totals['revenue'])],
                'orders' => [$totals['orders'], $previous['orders'] ?? null, (string) $totals['orders']],
                'average' => [ReportFormat::average($totals['revenue'], $totals['orders']) ?? 0, $previous === null ? null : ReportFormat::average($previous['revenue'], $previous['orders']) ?? 0, ReportFormat::money(ReportFormat::average($totals['revenue'], $totals['orders']))],
                'qty' => [$totals['qty'], $previous['qty'] ?? null, (string) $totals['qty']],
                'discount' => [$totals['discount'], $previous['discount'] ?? null, ReportFormat::money($totals['discount'])],
                'delivery' => [$totals['delivery'], $previous['delivery'] ?? null, ReportFormat::money($totals['delivery'])],
            ];

            if ($margin) {
                $tiles['margin'] = [$marginOf($totals), $previous === null ? null : $marginOf($previous), ReportFormat::money($marginOf($totals))];
                $tiles['margin_percent'] = [$marginOf($totals), null, ReportFormat::percent($marginOf($totals), $totals['costed'])];
            }
        @endphp

        <div style="display: grid; gap: 1rem; grid-template-columns: repeat(auto-fill, minmax(12rem, 1fr))">
            @foreach ($tiles as $name => [$now, $before, $shown])
                <x-filament::section>
                    <div class="text-sm text-gray-500 dark:text-gray-400">{{ __('reports.metrics.'.$name) }}</div>
                    <div class="text-2xl font-semibold">{{ $shown }}</div>
                    @if ($before !== null)
                        <div class="text-sm">{{ ReportFormat::change($now, $before) }}</div>
                    @endif
                </x-filament::section>
            @endforeach
        </div>

        @if ($margin)
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('reports.state.coverage', ['percent' => ReportFormat::percent($totals['costed'], $totals['goods'])]) }}</p>
        @endif

        @livewire(\App\Filament\Widgets\SalesChartWidget::class, ['from' => $range->first(), 'to' => $range->last(), 'granularity' => $grain], key('sales-chart-'.$range->first().'-'.$range->last().'-'.$grain))
    @endif

    @if ($activeTab === 'products')
        <x-filament::section>
            <div style="display: flex; flex-wrap: wrap; gap: 1rem; align-items: end; margin-bottom: 1rem">
                <label>
                    <span class="text-sm">{{ __('reports.filters.sort') }}</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="sort">
                            <option value="revenue">{{ __('reports.metrics.revenue') }}</option>
                            <option value="qty">{{ __('reports.metrics.qty') }}</option>
                            @if ($margin)
                                <option value="margin">{{ __('reports.metrics.margin') }}</option>
                            @endif
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <label>
                    <span class="text-sm">{{ __('reports.filters.category') }}</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="category">
                            <option value="">{{ __('reports.filters.all_categories') }}</option>
                            @foreach ($categoryOptions as $id => $name)
                                <option value="{{ $id }}">{{ $name }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <label style="display: flex; gap: .5rem; align-items: center">
                    <x-filament::input.checkbox wire:model.live="collapse" />
                    <span class="text-sm">{{ __('reports.filters.collapse') }}</span>
                </label>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-sm divide-y divide-gray-200 dark:divide-white/10">
                    <thead>
                        <tr>
                            <th class="{{ $head }}">{{ __('reports.columns.product') }}</th>
                            <th class="{{ $head }}">{{ __('reports.columns.variant') }}</th>
                            <th class="{{ $head }}">{{ __('reports.columns.sku') }}</th>
                            <th class="{{ $headRight }}">{{ __('reports.metrics.qty') }}</th>
                            <th class="{{ $headRight }}">{{ __('reports.metrics.orders') }}</th>
                            <th class="{{ $headRight }}">{{ __('reports.metrics.revenue') }}</th>
                            <th class="{{ $headRight }}">{{ __('reports.columns.share') }}</th>
                            @if ($margin)
                                <th class="{{ $headRight }}">{{ __('reports.metrics.cost') }}</th>
                                <th class="{{ $headRight }}">{{ __('reports.metrics.margin') }}</th>
                                <th class="{{ $headRight }}">{{ __('reports.metrics.margin_percent') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @forelse ($products as $row)
                            <tr wire:key="product-{{ $row['product_id'] }}-{{ $row['variant_id'] }}">
                                <td class="{{ $cell }}">
                                    @if ($canProducts && $row['product_id'] > 0)
                                        <a href="{{ $this->productUrl($row['product_id']) }}" class="underline">{{ $row['name'] }}</a>
                                    @else
                                        {{ $row['name'] }}
                                    @endif
                                </td>
                                <td class="{{ $cell }}">{{ $row['variant'] }}</td>
                                <td class="{{ $cell }}">{{ $row['sku'] }}</td>
                                <td class="{{ $right }}">{{ $row['qty'] }}</td>
                                <td class="{{ $right }}">{{ $row['orders'] }}</td>
                                <td class="{{ $right }}">{{ ReportFormat::money($row['revenue']) }}</td>
                                <td class="{{ $right }}">{{ ReportFormat::percent($row['revenue'], $totals['goods']) }}</td>
                                @if ($margin)
                                    <td class="{{ $right }}">{{ ReportFormat::money($row['cost']) }}</td>
                                    <td class="{{ $right }}">{{ ReportFormat::money($marginOf($row)) }}</td>
                                    <td class="{{ $right }}">{{ ReportFormat::percent($marginOf($row), $row['costed']) }}</td>
                                @endif
                            </tr>
                        @empty
                            <tr><td class="{{ $cell }}" colspan="10">{{ __('reports.state.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    @if ($activeTab === 'categories')
        <x-filament::section>
            <div class="overflow-x-auto" x-data="{ open: {} }">
                <table class="w-full text-sm divide-y divide-gray-200 dark:divide-white/10">
                    <thead>
                        <tr>
                            <th class="{{ $head }}">{{ __('reports.columns.category') }}</th>
                            <th class="{{ $headRight }}">{{ __('reports.metrics.revenue') }}</th>
                            <th class="{{ $headRight }}">{{ __('reports.metrics.qty') }}</th>
                            <th class="{{ $headRight }}">{{ __('reports.columns.share') }}</th>
                            @if ($margin)
                                <th class="{{ $headRight }}">{{ __('reports.metrics.margin') }}</th>
                                <th class="{{ $headRight }}">{{ __('reports.metrics.margin_percent') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @php
                            $byId = collect($categories)->keyBy('id');
                            $parents = collect($categories)->pluck('parent_id')->filter()->all();
                        @endphp
                        @forelse ($categories as $row)
                            @php
                                $chain = [];
                                for ($up = $row['parent_id']; $up !== null && $byId->has($up); $up = $byId[$up]['parent_id']) {
                                    $chain[] = $up;
                                }
                            @endphp
                            <tr wire:key="category-{{ $row['id'] }}" @if ($chain !== []) x-show="{{ implode(' && ', array_map(fn ($id) => "open[{$id}]", $chain)) }}" x-cloak @endif>
                                <td class="{{ $cell }}" style="padding-inline-start: {{ 0.75 + count($chain) * 1.25 }}rem">
                                    @if (in_array($row['id'], $parents, true))
                                        <button type="button" x-on:click="open[{{ $row['id'] }}] = ! open[{{ $row['id'] }}]" x-text="open[{{ $row['id'] }}] ? '−' : '+'">+</button>
                                    @endif
                                    {{ $row['name'] }}
                                </td>
                                <td class="{{ $right }}">{{ ReportFormat::money($row['revenue']) }}</td>
                                <td class="{{ $right }}">{{ $row['qty'] }}</td>
                                <td class="{{ $right }}">{{ ReportFormat::percent($row['revenue'], $totals['goods']) }}</td>
                                @if ($margin)
                                    <td class="{{ $right }}">{{ ReportFormat::money($marginOf($row)) }}</td>
                                    <td class="{{ $right }}">{{ ReportFormat::percent($marginOf($row), $row['costed']) }}</td>
                                @endif
                            </tr>
                        @empty
                            <tr><td class="{{ $cell }}" colspan="6">{{ __('reports.state.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    @if (in_array($activeTab, ['channels', 'sources', 'groups', 'promo', 'managers', 'payments', 'customers'], true))
        <x-filament::section>
            <div class="overflow-x-auto">
                <table class="w-full text-sm divide-y divide-gray-200 dark:divide-white/10">
                    <thead>
                        <tr>
                            <th class="{{ $head }}">{{ __('reports.columns.value') }}</th>
                            <th class="{{ $headRight }}"><button type="button" wire:click="$set('sort', 'qty')">{{ __('reports.metrics.orders') }}</button></th>
                            <th class="{{ $headRight }}"><button type="button" wire:click="$set('sort', 'revenue')">{{ __('reports.metrics.revenue') }}</button></th>
                            <th class="{{ $headRight }}">{{ __('reports.metrics.average') }}</th>
                            <th class="{{ $headRight }}">{{ __('reports.columns.share') }}</th>
                            @if ($activeTab === 'promo')
                                <th class="{{ $headRight }}">{{ __('reports.metrics.discount') }}</th>
                            @endif
                            @if ($margin)
                                <th class="{{ $headRight }}"><button type="button" wire:click="$set('sort', 'margin')">{{ __('reports.metrics.margin') }}</button></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @forelse ($rows as $index => $row)
                            @php
                                $m = $row['metrics'];
                                $url = $canOrders ? $this->ordersUrl($activeTab, $row['key']) : null;
                                $nested = $activeTab === 'sources' ? ($campaigns[$row['key']] ?? []) : [];
                            @endphp
                            <tr wire:key="row-{{ $activeTab }}-{{ $index }}">
                                <td class="{{ $cell }}">
                                    @if ($url !== null)
                                        <a href="{{ $url }}" class="underline">{{ $row['label'] }}</a>
                                    @else
                                        {{ $row['label'] }}
                                    @endif
                                    @if ($nested !== [])
                                        <details>
                                            <summary class="text-gray-500 dark:text-gray-400">{{ __('reports.columns.campaigns') }}</summary>
                                            <ul>
                                                @foreach ($nested as $campaign)
                                                    <li>{{ $campaign['label'] }}: {{ $campaign['metrics']['orders'] }} · {{ ReportFormat::money($campaign['metrics']['revenue']) }}</li>
                                                @endforeach
                                                @php
                                                    $restOrders = $m['orders'] - array_sum(array_map(fn ($c) => $c['metrics']['orders'], $nested));
                                                    $restRevenue = $m['revenue'] - array_sum(array_map(fn ($c) => $c['metrics']['revenue'], $nested));
                                                @endphp
                                                @if ($restOrders > 0)
                                                    <li>{{ __('reports.labels.no_campaign') }}: {{ $restOrders }} · {{ ReportFormat::money($restRevenue) }}</li>
                                                @endif
                                            </ul>
                                        </details>
                                    @endif
                                </td>
                                <td class="{{ $right }}">{{ $m['orders'] }}</td>
                                <td class="{{ $right }}">{{ ReportFormat::money($m['revenue']) }}</td>
                                <td class="{{ $right }}">{{ ReportFormat::money(ReportFormat::average($m['revenue'], $m['orders'])) }}</td>
                                <td class="{{ $right }}">{{ ReportFormat::percent($m['revenue'], $totals['revenue']) }}</td>
                                @if ($activeTab === 'promo')
                                    <td class="{{ $right }}">{{ ReportFormat::money($m['discount']) }}</td>
                                @endif
                                @if ($margin)
                                    <td class="{{ $right }}">{{ ReportFormat::money($marginOf($m)) }}</td>
                                @endif
                            </tr>
                        @empty
                            <tr><td class="{{ $cell }}" colspan="7">{{ __('reports.state.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    @if ($activeTab === 'customers')
        @php
            $kinds = ['new', 'repeat'];
            $revenueOf = collect($rows)->keyBy('key');
            $buckets = $range->buckets($grain);
        @endphp
        <x-filament::section>
            <p>{{ __('reports.columns.repeat_share', ['percent' => ReportFormat::percent($revenueOf['repeat']['metrics']['orders'] ?? 0, $totals['orders'])]) }}</p>
            <div class="overflow-x-auto" style="margin-top: .75rem">
                <table class="w-full text-sm divide-y divide-gray-200 dark:divide-white/10">
                    <thead>
                        <tr>
                            <th class="{{ $head }}">{{ __('reports.columns.period') }}</th>
                            @foreach ($kinds as $kind)
                                <th class="{{ $headRight }}">{{ __('reports.labels.'.$kind) }}: {{ __('reports.metrics.orders') }}</th>
                                <th class="{{ $headRight }}">{{ __('reports.labels.'.$kind) }}: {{ __('reports.metrics.revenue') }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($buckets as $bucket)
                            <tr wire:key="bucket-{{ $bucket }}">
                                <td class="{{ $cell }}">{{ ReportPeriod::bucketLabel($bucket, $grain) }}</td>
                                @foreach ($kinds as $kind)
                                    <td class="{{ $right }}">{{ $series[$kind][$bucket]['orders'] ?? 0 }}</td>
                                    <td class="{{ $right }}">{{ ReportFormat::money($series[$kind][$bucket]['revenue'] ?? 0) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    <x-filament-actions::modals />
</x-filament-panels::page>
