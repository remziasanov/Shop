<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <title>{{ __('certificates.pdf.title') }}</title>
    <style>
        @page { margin: 18pt; }
        * { font-family: 'DejaVu Sans', sans-serif; }
        body { font-size: 8.5pt; line-height: 1.2; color: {{ $colors['ink'] }}; }
        .page { page-break-after: always; }
        .page.last { page-break-after: auto; }
        .card { border: 2pt solid {{ $colors['primary'] }}; border-radius: {{ $radius }}px; background-color: {{ $colors['surface'] }}; padding: 10pt 16pt; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; }
        .logo { max-height: 32pt; max-width: 130pt; }
        .shop { font-size: 11pt; font-weight: bold; }
        h1 { font-size: 16pt; margin: 4pt 0 0 0; color: {{ $colors['primary'] }}; }
        .amount { font-size: 24pt; font-weight: bold; margin: 0; }
        .code { margin: 5pt 0; padding: 6pt; text-align: center; font-size: 17pt; letter-spacing: 2pt; font-weight: bold; border: 1pt dashed {{ $colors['line'] }}; border-radius: {{ $radius }}px; background-color: {{ $colors['bg'] }}; }
        .muted { color: {{ $colors['muted'] }}; }
        .badge { color: {{ $colors['onAccent'] }}; background-color: {{ $colors['accent'] }}; padding: 2pt 8pt; border-radius: {{ $radius }}px; }
        p { margin: 0 0 2pt 0; }
        .terms { margin-top: 5pt; font-size: 6.5pt; line-height: 1.15; }
    </style>
</head>
<body>
@foreach ($cards as $card)
    <div class="page @if ($loop->last) last @endif">
        <div class="card">
            {{-- The logo and the name share a row, the title and the nominal too: every text below has a fixed room (GC-30). --}}
            <table>
                <tr>
                    @if ($logo)
                        <td style="width: 140pt; vertical-align: middle;"><img class="logo" src="{{ $logo }}" alt=""></td>
                    @endif
                    <td style="vertical-align: middle;"><p class="shop" style="font-size: {{ $shop['size'] }}pt;">{{ $shop['lines'][0] ?? '' }}</p></td>
                    <td style="text-align: right; width: 80pt; vertical-align: middle;"><span class="badge">{{ $card['number'] }}</span></td>
                </tr>
            </table>
            <table>
                <tr>
                    <td style="vertical-align: bottom;"><h1>{{ __('certificates.pdf.title') }}</h1></td>
                    <td style="text-align: right; vertical-align: bottom;"><p class="amount">{{ $card['amount'] }}</p></td>
                </tr>
            </table>
            @foreach (['recipient', 'message'] as $block)
                @if ($card[$block])
                    <p style="font-size: {{ $card[$block]['size'] }}pt;">{!! implode('<br>', array_map('e', $card[$block]['lines'])) !!}</p>
                @endif
            @endforeach
            <div class="code">{{ $card['code'] }}</div>
            <p>{{ $card['expires'] ? __('certificates.pdf.expires', ['date' => $card['expires']]) : __('certificates.pdf.no_expiry') }}</p>
            <p class="muted">{{ $site }}</p>
            @if ($checkUrl)
                <p class="muted">{{ __('certificates.pdf.check', ['url' => $checkUrl]) }}</p>
            @endif
            @if ($terms !== null)
                <p class="terms muted" style="font-size: {{ $terms['size'] }}pt;">{!! implode('<br>', array_map('e', $terms['lines'])) !!}</p>
            @endif
        </div>
    </div>
@endforeach
</body>
</html>
