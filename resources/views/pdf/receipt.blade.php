<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    @include('pdf.partials.style')
</head>
<body>
@include('pdf.partials.header')

<h1>{{ $title }}</h1>

<table class="plain" style="margin-top: 6pt;">
    <tr>
        <td class="muted" style="width: 20%;">{{ __('receiving.pdf.recipient') }}</td>
        <td><strong>{{ $general->shop_name }}</strong>@if ($legal->seller_details)<br>{!! nl2br(e($legal->seller_details)) !!}@endif</td>
    </tr>
    <tr>
        <td class="muted">{{ __('receiving.fields.supplier') }}</td>
        <td>{{ $receipt->supplier ?? '—' }}</td>
    </tr>
    @if ($receipt->supplier_doc_number || $receipt->supplier_doc_date)
        <tr>
            <td class="muted">{{ __('receiving.pdf.supplier_document') }}</td>
            <td>{{ $receipt->supplier_doc_number }}@if ($receipt->supplier_doc_date) {{ __('receiving.pdf.of_date', ['date' => $receipt->supplier_doc_date->format('d.m.Y')]) }}@endif</td>
        </tr>
    @endif
    @if ($receipt->status->value !== 'posted')
        <tr>
            <td class="muted">{{ __('receiving.fields.status') }}</td>
            <td>{{ $receipt->status->label() }}</td>
        </tr>
    @endif
</table>

@php($number = 0)
@foreach ($chunks as $chunk)
    <table class="grid" style="margin-top: {{ $loop->first ? '10pt' : '0' }};">
        @if ($loop->first)
            <thead>
            <tr>
                <th style="width: 6%;">№</th>
                <th style="width: 16%;">{{ __('receiving.pdf.sku') }}</th>
                <th>{{ __('receiving.pdf.name') }}</th>
                <th class="num" style="width: 10%;">{{ __('receiving.pdf.qty') }}</th>
                <th class="num" style="width: 14%;">{{ __('receiving.pdf.price') }}</th>
                <th class="num" style="width: 15%;">{{ __('receiving.pdf.sum') }}</th>
            </tr>
            </thead>
        @endif
        <tbody>
        @foreach ($chunk as $item)
            <tr>
                <td style="width: 6%;">{{ ++$number }}</td>
                <td style="width: 16%;">{{ $item->sku }}</td>
                <td>{{ $item->name }}@if ($item->variant_label) ({{ $item->variant_label }})@endif</td>
                <td class="num" style="width: 10%;">{{ $item->qty }}</td>
                <td class="num" style="width: 14%;">{{ $money($item->price) }}</td>
                <td class="num" style="width: 15%;">{{ $money($item->price === null ? null : $item->total) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endforeach

<table class="totals">
    <tr><td>{{ __('receiving.fields.items_count') }}</td><td class="right">{{ $receipt->items_count }}</td></tr>
    <tr><td>{{ __('receiving.fields.units_count') }}</td><td class="right">{{ $receipt->units_count }}</td></tr>
    <tr class="grand"><td>{{ __('receiving.pdf.total') }}</td><td class="right">{{ $money($receipt->total) }}</td></tr>
</table>

<div class="words">{{ __('receiving.pdf.total_in_words', ['words' => $totalInWords]) }}</div>

<table class="signs">
    <tr>
        <td>{{ __('receiving.pdf.handed_over') }}<br><br><div class="sign-line">{{ __('receiving.pdf.signature') }}</div></td>
        <td>{{ __('receiving.pdf.accepted') }}<br><br><div class="sign-line">{{ __('receiving.pdf.signature') }}</div></td>
    </tr>
</table>
</body>
</html>
