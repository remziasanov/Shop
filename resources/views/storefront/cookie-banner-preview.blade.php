{{-- CK-16: preview of the banner in the active theme (admin only); the buttons do nothing. --}}
<!DOCTYPE html>
<html lang="ru" @isset($theme) {!! $theme->htmlAttributes() !!} @endisset>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ __('cookies.admin.preview_title') }}</title>
    @includeIf('storefront.partials.theme-head')
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-bg text-ink antialiased">
    <h1 class="p-4 text-lg font-semibold">{{ __('cookies.admin.preview_title') }}</h1>
    <div data-cookie-banner class="fixed inset-x-0 bottom-0 border-t border-line bg-surface p-4 shadow-lg">
        <div class="mx-auto flex max-w-7xl flex-col gap-3">
            <p class="text-sm text-ink-soft">{{ $text }}</p>
            <div class="grid gap-2 sm:flex sm:flex-wrap sm:justify-end">
                @foreach ($choice ? ['all', 'necessary', 'configure'] : ['accept'] as $button)
                    <span class="inline-flex min-h-11 items-center justify-center rounded-btn border border-primary bg-primary px-4 py-2 text-sm font-medium text-on-primary">{{ $button === 'accept' ? __('seo.cookie.accept') : __('cookies.buttons.'.$button) }}</span>
                @endforeach
            </div>
        </div>
    </div>
</body>
</html>
