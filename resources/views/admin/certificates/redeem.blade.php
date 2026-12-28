<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('certificates.redeem.title', ['number' => $order->number]) }}</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 0 auto; max-width: 30rem; padding: 2rem 1rem; }
        input, button { font: inherit; min-height: 2.75rem; padding: 0 .75rem; }
        input[type=text] { width: 100%; box-sizing: border-box; margin-bottom: .75rem; }
    </style>
</head>
<body>
<main>
    <h1>{{ __('certificates.redeem.title', ['number' => $order->number]) }}</h1>
    @if ($error !== null)
        <p role="alert">{{ $error }}</p>
    @endif
    @if ($preview === null)
        <form method="post" action="{{ route('admin.certificates.redeem.preview', $order) }}">
            @csrf
            <label for="certificate_code">{{ __('certificates.find.label') }}</label>
            <input type="text" id="certificate_code" name="certificate_code" autocomplete="off" autocapitalize="characters" spellcheck="false" required maxlength="100">
            <button type="submit">{{ __('certificates.redeem.check') }}</button>
        </form>
    @else
        <p data-redeem-preview>{{ __('certificates.redeem.preview', ['code' => $preview['tail'], 'balance' => $preview['balance'], 'amount' => $preview['amount'], 'left' => $preview['left']]) }}</p>
        <form method="post" action="{{ route('admin.certificates.redeem.confirm', $order) }}">
            @csrf
            <input type="hidden" name="certificate_id" value="{{ $preview['certificate_id'] }}">
            <input type="hidden" name="amount" value="{{ $preview['amount_value'] }}">
            <input type="hidden" name="version" value="{{ $order->version }}">
            <button type="submit">{{ __('certificates.redeem.confirm') }}</button>
        </form>
    @endif
    <p><a href="{{ $back }}">{{ __('certificates.redeem.back') }}</a></p>
</main>
</body>
</html>
