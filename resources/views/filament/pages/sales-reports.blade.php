@php
    use App\Services\Reports\ReportFormat;
    use App\Services\Reports\ReportPeriod;
    use App\Services\Reports\SalesReportQuery;

    $marginOf = fn (array $m): int => $m['costed'] - $m['cost'];
@endphp

<x-filament-panels::page>
    @include('filament.pages.partials.sales-reports-styles')

    @if ($zone !== null)
        <x-filament::section>
            <p>{{ __('reports.state.zone', ['stored' => $zone, 'current' => config('app.timezone')]) }}</p>
            <div style="margin-top: .75rem">{{ $this->rebuildAction }}</div>
        </x-filament::section>
    @endif

    <x-filament::section>
        <div style="display: flex; flex-wrap: wrap; gap: 1rem; align-items: end">
            <label>
                <span class="rp-label">{{ __('reports.filters.period') }}</span>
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
                        <span class="rp-label">{{ __('reports.filters.'.$field) }}</span>
                        <x-filament::input.wrapper>
                            <x-filament::input type="date" wire:model.live="{{ $field }}" />
                        </x-filament::input.wrapper>
                    </label>
                @endforeach
            @endif

            <label>
                <span class="rp-label">{{ __('reports.filters.granularity') }}</span>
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
                <span>{{ __('reports.filters.compare') }}</span>
            </label>
        </div>

        <div class="rp-muted" style="margin-top: .75rem">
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

            // GC-33: only when such sales happened.
            // LP-33.
            if ($totals['points'] > 0) {
                $tiles['points'] = [$totals['points'], $previous['points'] ?? null, ReportFormat::money($totals['points'])];
            }

            if ($totals['certificate'] > 0) {
                $tiles['certificate'] = [$totals['certificate'], $previous['certificate'] ?? null, ReportFormat::money($totals['certificate'])];
            }

            if ($margin) {
                $tiles['margin'] = [$marginOf($totals), $previous === null ? null : $marginOf($previous), ReportFormat::money($marginOf($totals))];
                $tiles['margin_percent'] = [$marginOf($totals), null, ReportFormat::percent($marginOf($totals), $totals['costed'])];
            }

            if ($returns) {
                $returnAmount = fn (array $m): int => $m['return_goods'] + $m['return_delivery'];
                $net = fn (array $m): int => $m['revenue'] - $returnAmount($m);
                $tiles['returns'] = [$totals['returns'], $previous['returns'] ?? null, (string) $totals['returns']];
                $tiles['return_qty'] = [$totals['return_qty'], $previous['return_qty'] ?? null, (string) $totals['return_qty']];
                $tiles['return_amount'] = [$returnAmount($totals), $previous === null ? null : $returnAmount($previous), ReportFormat::money($returnAmount($totals))];
                $tiles['revenue_net'] = [$net($totals), $previous === null ? null : $net($previous), ReportFormat::money($net($totals))];

                if ($margin) {
                    $marginNet = fn (array $m): int => $marginOf($m) - ($m['return_costed'] - $m['return_cost']);
                    $tiles['margin_net'] = [$marginNet($totals), $previous === null ? null : $marginNet($previous), ReportFormat::money($marginNet($totals))];
                }
            }
        @endphp

        <div style="display: grid; gap: 1rem; grid-template-columns: repeat(auto-fill, minmax(12rem, 1fr))">
            @foreach ($tiles as $name => [$now, $before, $shown])
                <x-filament::section>
                    <div class="rp-muted">{{ __('reports.metrics.'.$name) }}</div>
                    <div class="rp-value">{{ $shown }}</div>
                    @if ($before !== null)
                        <div class="rp-label">{{ ReportFormat::change($now, $before) }}</div>
                    @endif
                </x-filament::section>
            @endforeach
        </div>

        @if ($margin)
            <p class="rp-muted">{{ __('reports.state.coverage', ['percent' => ReportFormat::percent($totals['costed'], $totals['goods'])]) }}</p>
        @endif

        @livewire(\App\Filament\Widgets\SalesChartWidget::class, ['from' => $range->first(), 'to' => $range->last(), 'granularity' => $grain], key('sales-chart-'.$range->first().'-'.$range->last().'-'.$grain))
    @endif

    @if ($activeTab === 'products')
        <x-filament::section>
            <div style="display: flex; flex-wrap: wrap; gap: 1rem; align-items: end; margin-bottom: 1rem">
                <label>
                    <span class="rp-label">{{ __('reports.filters.sort') }}</span>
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
                    <span class="rp-label">{{ __('reports.filters.category') }}</span>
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
                    <span>{{ __('reports.filters.collapse') }}</span>
                </label>
            </div>

            <div class="rp-scroll">
                <table class="rp-table">
                    <thead>
                        <tr>
                            <th class="rp-name">{{ __('reports.columns.product') }}</th>
                            <th>{{ __('reports.columns.variant') }}</th>
                            <th>{{ __('reports.columns.sku') }}</th>
                            <th class="rp-num">{{ __('reports.metrics.qty') }}</th>
                            <th class="rp-num">{{ __('reports.metrics.orders') }}</th>
                            <th class="rp-num">{{ __('reports.metrics.revenue') }}</th>
                            <th class="rp-num">{{ __('reports.columns.share') }}</th>
                            @if ($margin)
                                <th class="rp-num">{{ __('reports.metrics.cost') }}</th>
                                <th class="rp-num">{{ __('reports.metrics.margin') }}</th>
                                <th class="rp-num">{{ __('reports.metrics.margin_percent') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($products as $row)
                            <tr wire:key="product-{{ $row['product_id'] }}-{{ $row['variant_id'] }}">
                                <td>
                                    @if ($canProducts && $row['product_id'] > 0)
                                        <a href="{{ $this->productUrl($row['product_id']) }}">{{ $row['name'] }}</a>
                                    @else
                                        {{ $row['name'] }}
                                    @endif
                                </td>
                                <td>{{ $row['variant'] }}</td>
                                <td>{{ $row['sku'] }}</td>
                                <td class="rp-num">{{ $row['qty'] }}</td>
                                <td class="rp-num">{{ $row['orders'] }}</td>
                                <td class="rp-num">{{ ReportFormat::money($row['revenue']) }}</td>
                                <td class="rp-num">{{ ReportFormat::percent($row['revenue'], $totals['goods']) }}</td>
                                @if ($margin)
                                    <td class="rp-num">{{ ReportFormat::money($row['cost']) }}</td>
                                    <td class="rp-num">{{ ReportFormat::money($marginOf($row)) }}</td>
                                    <td class="rp-num">{{ ReportFormat::percent($marginOf($row), $row['costed']) }}</td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="10">{{ __('reports.state.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    @if ($activeTab === 'categories')
        <x-filament::section>
            <div class="rp-scroll" x-data="{ open: {} }">
                <table class="rp-table">
                    <thead>
                        <tr>
                            <th>{{ __('reports.columns.category') }}</th>
                            <th class="rp-num">{{ __('reports.metrics.revenue') }}</th>
                            <th class="rp-num">{{ __('reports.metrics.qty') }}</th>
                            <th class="rp-num">{{ __('reports.columns.share') }}</th>
                            @if ($margin)
                                <th class="rp-num">{{ __('reports.metrics.margin') }}</th>
                                <th class="rp-num">{{ __('reports.metrics.margin_percent') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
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
                                <td style="padding-inline-start: {{ 0.75 + count($chain) * 1.25 }}rem">
                                    @if (in_array($row['id'], $parents, true))
                                        <button type="button" x-on:click="open[{{ $row['id'] }}] = ! open[{{ $row['id'] }}]" x-text="open[{{ $row['id'] }}] ? '−' : '+'">+</button>
                                    @endif
                                    {{ $row['name'] }}
                                </td>
                                <td class="rp-num">{{ ReportFormat::money($row['revenue']) }}</td>
                                <td class="rp-num">{{ $row['qty'] }}</td>
                                <td class="rp-num">{{ ReportFormat::percent($row['revenue'], $totals['goods']) }}</td>
                                @if ($margin)
                                    <td class="rp-num">{{ ReportFormat::money($marginOf($row)) }}</td>
                                    <td class="rp-num">{{ ReportFormat::percent($marginOf($row), $row['costed']) }}</td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="6">{{ __('reports.state.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    @if (in_array($activeTab, ['channels', 'sources', 'groups', 'promo', 'managers', 'payments', 'customers', 'price_sources'], true))
        <x-filament::section>
            <div class="rp-scroll">
                <table class="rp-table">
                    <thead>
                        <tr>
                            <th>{{ __('reports.columns.value') }}</th>
                            <th class="rp-num"><button type="button" wire:click="$set('sort', 'qty')">{{ __('reports.metrics.orders') }}</button></th>
                            <th class="rp-num"><button type="button" wire:click="$set('sort', 'revenue')">{{ __('reports.metrics.revenue') }}</button></th>
                            <th class="rp-num">{{ __('reports.metrics.average') }}</th>
                            <th class="rp-num">{{ __('reports.columns.share') }}</th>
                            @if ($activeTab === 'promo')
                                <th class="rp-num">{{ __('reports.metrics.discount') }}</th>
                            @endif
                            @if ($margin)
                                <th class="rp-num"><button type="button" wire:click="$set('sort', 'margin')">{{ __('reports.metrics.margin') }}</button></th>
                            @endif
                            @if ($returns)
                                <th class="rp-num">{{ __('reports.metrics.return_amount') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $index => $row)
                            @php
                                $m = $row['metrics'];
                                $url = $canOrders ? $this->ordersUrl($activeTab, $row['key']) : null;
                                $nested = $activeTab === 'sources' ? ($campaigns[$row['key']] ?? []) : [];
                            @endphp
                            <tr wire:key="row-{{ $activeTab }}-{{ $index }}">
                                <td>
                                    @if ($url !== null)
                                        <a href="{{ $url }}">{{ $row['label'] }}</a>
                                    @else
                                        {{ $row['label'] }}
                                    @endif
                                    @if ($nested !== [])
                                        <details>
                                            <summary class="rp-muted">{{ __('reports.columns.campaigns') }}</summary>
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
                                <td class="rp-num">{{ $m['orders'] }}</td>
                                <td class="rp-num">{{ ReportFormat::money($m['revenue']) }}</td>
                                <td class="rp-num">{{ ReportFormat::money(ReportFormat::average($m['revenue'], $m['orders'])) }}</td>
                                <td class="rp-num">{{ ReportFormat::percent($m['revenue'], $totals['revenue']) }}</td>
                                @if ($activeTab === 'promo')
                                    <td class="rp-num">{{ ReportFormat::money($m['discount']) }}</td>
                                @endif
                                @if ($margin)
                                    <td class="rp-num">{{ ReportFormat::money($marginOf($m)) }}</td>
                                @endif
                                @if ($returns)
                                    <td class="rp-num">{{ ReportFormat::money($m['return_goods'] + $m['return_delivery']) }}</td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="8">{{ __('reports.state.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    @if ($activeTab === 'returns')
        @php $returnTotal = $totals['return_goods'] + $totals['return_delivery']; @endphp
        <x-filament::section>
            <x-slot name="heading">{{ __('reports.returns.by_reason') }}</x-slot>
            <div class="rp-scroll">
                <table class="rp-table">
                    <thead>
                        <tr>
                            <th>{{ __('reports.returns.reason') }}</th>
                            <th class="rp-num">{{ __('reports.metrics.returns') }}</th>
                            <th class="rp-num">{{ __('reports.metrics.return_qty') }}</th>
                            <th class="rp-num">{{ __('reports.returns.restocked') }}</th>
                            <th class="rp-num">{{ __('reports.returns.written_off') }}</th>
                            <th class="rp-num">{{ __('reports.metrics.return_amount') }}</th>
                            <th class="rp-num">{{ __('reports.columns.share') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            @php
                                $m = $row['metrics'];
                                $amount = $m['return_goods'] + $m['return_delivery'];
                            @endphp
                            <tr wire:key="reason-{{ $row['key'] }}">
                                <td>{{ $row['label'] }}</td>
                                <td class="rp-num">{{ $m['returns'] }}</td>
                                <td class="rp-num">{{ $m['return_qty'] }}</td>
                                <td class="rp-num">{{ $m['restock_qty'] }}</td>
                                <td class="rp-num">{{ $m['return_qty'] - $m['restock_qty'] }}</td>
                                <td class="rp-num">{{ ReportFormat::money($amount) }}</td>
                                <td class="rp-num">{{ ReportFormat::percent($amount, $returnTotal) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7">{{ __('reports.returns.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>
        <x-filament::section>
            <x-slot name="heading">{{ __('reports.returns.by_product') }}</x-slot>
            <div class="rp-scroll">
                <table class="rp-table">
                    <thead>
                        <tr>
                            <th class="rp-name">{{ __('reports.columns.product') }}</th>
                            <th>{{ __('reports.columns.variant') }}</th>
                            <th>{{ __('reports.columns.sku') }}</th>
                            <th class="rp-num">{{ __('reports.metrics.return_qty') }}</th>
                            <th class="rp-num">{{ __('reports.returns.sold') }}</th>
                            <th class="rp-num">{{ __('reports.returns.rate') }}</th>
                            <th class="rp-num">{{ __('reports.metrics.return_amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($returned as $row)
                            <tr wire:key="returned-{{ $row['product_id'] }}-{{ $row['variant_id'] }}">
                                <td>
                                    @if ($canProducts && $row['product_id'] > 0)
                                        <a href="{{ $this->productUrl($row['product_id']) }}">{{ $row['name'] }}</a>
                                    @else
                                        {{ $row['name'] }}
                                    @endif
                                </td>
                                <td>{{ $row['variant'] }}</td>
                                <td>{{ $row['sku'] }}</td>
                                <td class="rp-num">{{ $row['returned'] }}</td>
                                <td class="rp-num">{{ $row['sold'] }}</td>
                                <td class="rp-num">{{ $row['sold'] > 0 && ! $row['bundle'] ? ReportFormat::percent($row['returned'], $row['sold']) : '—' }}</td>
                                <td class="rp-num">{{ ReportFormat::money($row['amount']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7">{{ __('reports.returns.empty') }}</td></tr>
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
        @livewire(\App\Filament\Widgets\SalesChartWidget::class, ['from' => $range->first(), 'to' => $range->last(), 'granularity' => $grain, 'customers' => true], key('customers-chart-'.$range->first().'-'.$range->last().'-'.$grain))
        <x-filament::section>
            <p>{{ __('reports.columns.repeat_share', ['percent' => ReportFormat::percent($revenueOf['repeat']['metrics']['orders'] ?? 0, $totals['orders'])]) }}</p>
            <div class="rp-scroll" style="margin-top: .75rem">
                <table class="rp-table">
                    <thead>
                        <tr>
                            <th>{{ __('reports.columns.period') }}</th>
                            @foreach ($kinds as $kind)
                                <th class="rp-num">{{ __('reports.labels.'.$kind) }}: {{ __('reports.metrics.orders') }}</th>
                                <th class="rp-num">{{ __('reports.labels.'.$kind) }}: {{ __('reports.metrics.revenue') }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($buckets as $bucket)
                            <tr wire:key="bucket-{{ $bucket }}">
                                <td>{{ ReportPeriod::bucketLabel($bucket, $grain) }}</td>
                                @foreach ($kinds as $kind)
                                    <td class="rp-num">{{ $series[$kind][$bucket]['orders'] ?? 0 }}</td>
                                    <td class="rp-num">{{ ReportFormat::money($series[$kind][$bucket]['revenue'] ?? 0) }}</td>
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
