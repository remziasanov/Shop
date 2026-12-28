<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('certificates.code_page.title', ['number' => $certificate->number]) }}</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 0 auto; max-width: 34rem; padding: 2rem 1rem; }
        .code { font-family: ui-monospace, monospace; font-size: 1.5rem; font-weight: 700; letter-spacing: .08em; padding: 1rem; border: 1px dashed; text-align: center; overflow-wrap: anywhere; }
        a { display: inline-block; margin-right: 1rem; min-height: 2.75rem; line-height: 2.75rem; }
    </style>
</head>
<body>
<main>
    <h1>{{ __('certificates.code_page.title', ['number' => $certificate->number]) }}</h1>
    <p>{{ __($issued ? 'certificates.code_page.issued_hint' : 'certificates.code_page.hint') }}</p>
    <p class="code" data-certificate-code>{{ $code }}</p>
    <p>
        @if ($pdf)
            <a href="{{ route('admin.certificates.pdf', ['certificate' => $certificate->id]) }}">{{ __('certificates.code_page.pdf') }}</a>
        @endif
        <a href="{{ $back }}">{{ __('certificates.code_page.back') }}</a>
    </p>
    @if ($send)
        <form method="post" action="{{ route('admin.certificates.send', ['certificate' => $certificate->id]) }}">
            @csrf
            <button type="submit">{{ __('certificates.sending.action') }}</button>
        </form>
    @endif
</main>
</body>
</html>
