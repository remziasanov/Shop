<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('certificates.find.title') }}</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 0 auto; max-width: 30rem; padding: 2rem 1rem; }
        input, button { font: inherit; min-height: 2.75rem; padding: 0 .75rem; }
        input { width: 100%; box-sizing: border-box; margin-bottom: .75rem; }
    </style>
</head>
<body>
<main>
    <h1>{{ __('certificates.find.title') }}</h1>
    @if ($error !== null)
        <p role="alert">{{ $error }}</p>
    @endif
    <form method="post" action="{{ route('admin.certificates.find') }}">
        @csrf
        <label for="certificate_code">{{ __('certificates.find.label') }}</label>
        <input id="certificate_code" name="certificate_code" autocomplete="off" autocapitalize="characters" spellcheck="false" required maxlength="100">
        <button type="submit">{{ __('certificates.find.button') }}</button>
    </form>
    <p><a href="{{ \App\Filament\Resources\GiftCertificates\GiftCertificateResource::getUrl('index') }}">{{ __('certificates.code_page.back') }}</a></p>
</main>
</body>
</html>
