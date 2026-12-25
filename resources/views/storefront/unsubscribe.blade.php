{{-- SB-07: the refusal of advertising mail. $state: ask (the button), done. A page of its own: no header, counters, age
     gate or Livewire, so it works without JavaScript, in closed mode and while every feature is off. --}}
<!DOCTYPE html>
<html lang="ru" @isset($theme) {!! $theme->htmlAttributes() !!} @endisset>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ __('consent.unsubscribe.title') }}</title>
    @includeIf('storefront.partials.theme-head')
    @vite(['resources/css/app.css'])
</head>
<body class="flex min-h-screen flex-col bg-bg text-ink antialiased">
    <main class="mx-auto w-full max-w-md flex-1 px-4 py-10">
        <p class="text-sm font-semibold">{{ \App\Support\ShopName::get() }}</p>
        <div class="mt-4 rounded-card border border-line bg-surface p-6">
            <h1 class="text-2xl font-bold">{{ __('consent.unsubscribe.title') }}</h1>
            <p class="mt-2 text-ink-mid">{{ __('consent.unsubscribe.'.$state) }}</p>
            @if ($email !== '')
                <p class="mt-2 text-sm text-ink-soft" data-unsubscribe-email>{{ $email }}</p>
            @endif
            @if ($action !== null)
                <form method="post" action="{{ $action }}" class="mt-4">
                    @csrf
                    <x-account.button class="min-h-11">{{ __('consent.unsubscribe.button') }}</x-account.button>
                </form>
            @else
                <p class="mt-4 text-sm"><a href="{{ route('customer.notifications') }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('consent.unsubscribe.resubscribe') }}</a></p>
            @endif
        </div>
    </main>
</body>
</html>
