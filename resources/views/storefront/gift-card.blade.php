{{-- GC-17: the certificate balance page. A page of its own without header, counters or Livewire: it works without
     JavaScript and never puts the code into an address, the session or a component. Theme tokens only (TH-06). --}}
<!DOCTYPE html>
<html lang="ru" @isset($theme) {!! $theme->htmlAttributes() !!} @endisset>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ __('certificates.check.title') }}</title>
    @includeIf('storefront.partials.theme-head')
    @vite(['resources/css/app.css'])
</head>
<body class="flex min-h-screen flex-col bg-bg text-ink antialiased">
    <main class="mx-auto w-full max-w-md flex-1 px-4 py-10">
        <p class="text-sm font-semibold"><a href="{{ url('/') }}" class="inline-flex min-h-11 items-center">{{ \App\Support\ShopName::get() }}</a></p>
        <div class="mt-2 rounded-card border border-line bg-surface p-6">
            <h1 class="text-2xl font-bold">{{ __('certificates.check.title') }}</h1>

            <form method="post" action="{{ route('gift-card.check') }}" class="mt-4">
                @csrf
                <label for="certificate_code" class="block text-sm font-medium">{{ __('certificates.check.label') }}</label>
                <input id="certificate_code" name="certificate_code" type="text" inputmode="text" autocomplete="off" autocapitalize="characters"
                    spellcheck="false" maxlength="100" required
                    class="mt-1 min-h-11 w-full rounded-btn border border-line bg-surface px-3 font-mono uppercase text-ink">
                <x-account.button class="mt-3 min-h-11">{{ __('certificates.check.button') }}</x-account.button>
            </form>

            @if ($lookup?->error !== null)
                <p class="mt-4 text-sm text-danger" role="alert" data-certificate-error>{{ $lookup->error }}</p>
            @endif

            @if ($certificate !== null)
                <dl class="mt-4 space-y-1" data-certificate-result>
                    <div class="flex justify-between gap-3"><dt class="text-ink-soft">{{ __('certificates.check.number') }}</dt><dd>{{ $certificate->maskedCode() }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-ink-soft">{{ __('certificates.check.balance') }}</dt><dd class="font-bold" data-certificate-balance>{{ \App\Support\Money::format(\App\Support\Money::fromRubles($certificate->balance)) }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-ink-soft">{{ __('certificates.check.expires') }}</dt><dd>{{ $certificate->expires_at?->format('d.m.Y') ?? __('certificates.check.no_expiry') }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-ink-soft">{{ __('certificates.check.status') }}</dt><dd>{{ $certificate->status->label() }}</dd></div>
                </dl>

                @if ($operations->isNotEmpty())
                    <h2 class="mt-5 text-lg font-bold">{{ __('certificates.check.operations') }}</h2>
                    <ul class="mt-2 space-y-1 text-sm">
                        @foreach ($operations as $operation)
                            <li class="flex justify-between gap-3">
                                <span>{{ $operation->kind->label() }}, {{ $operation->created_at->format('d.m.Y') }}</span>
                                <span>{{ (\App\Support\Money::fromRubles($operation->amount) > 0 ? '+' : '').\App\Support\Money::format(\App\Support\Money::fromRubles($operation->amount)) }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            @endif
        </div>
    </main>
</body>
</html>
