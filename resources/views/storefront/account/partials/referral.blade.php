{{-- LP-44: «Приведи друга»: the terms, the link and invitations without names, addresses or reasons of a refusal. --}}
<section id="referral" class="mt-6 scroll-mt-4 rounded-card border border-line p-4" aria-labelledby="referral-title" data-referral>
    <h2 id="referral-title" class="text-lg font-semibold">{{ __('loyalty.referral.title') }}</h2>
    <p class="mt-2 text-sm">{{ __('loyalty.referral.terms', [
        'referrer' => trans_choice('loyalty.referral.points', $settings->referral_referrer_points, ['count' => $settings->referral_referrer_points]),
        'friend' => trans_choice('loyalty.referral.points', $settings->referral_friend_points, ['count' => $settings->referral_friend_points]),
        'min' => number_format($settings->referral_min_order, 0, ',', ' '),
    ]) }}</p>
    @if (trim($settings->referral_terms) !== '')
        <p class="mt-2 whitespace-pre-line text-sm text-ink-mid">{{ $settings->referral_terms }}</p>
    @endif

    @if ($referral['friend'] !== null)
        <p class="mt-3 rounded-btn bg-surface-2 p-3 text-sm" data-referral-friend>{{ $referral['friend']['state'] }}</p>
    @endif

    @if ($referral['phone_needed'])
        <a href="{{ route('customer.phone') }}" class="mt-3 inline-flex min-h-11 items-center rounded-btn bg-primary px-5 py-2 font-medium text-on-primary hover:opacity-90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary" data-referral-phone>{{ __('loyalty.referral.phone_needed') }}</a>
    @endif

    @if ($referral['invite'] !== null)
        @php($invite = $referral['invite'])
        @foreach (array_filter(['link' => $invite['url'], 'telegram_link' => $invite['telegram']]) as $label => $url)
            <div class="mt-3" x-data="{ copied: false, canShare: typeof navigator.share === 'function' }" data-referral-{{ str_replace('_', '-', $label) }}>
                <label class="block text-sm font-medium" for="referral-{{ $label }}">{{ __('loyalty.referral.'.$label) }}</label>
                <input id="referral-{{ $label }}" type="text" readonly value="{{ $url }}" x-on:focus="$el.select()" class="mt-1 block w-full min-w-0 rounded-btn border border-line bg-surface px-3 py-2 text-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                <div class="mt-2 flex flex-wrap gap-2">
                    <button type="button" class="inline-flex min-h-11 items-center rounded-btn border border-primary px-4 py-2 text-sm font-medium text-primary hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                        x-on:click="navigator.clipboard.writeText(@js($url)).then(() => { copied = true; setTimeout(() => copied = false, 2000) })">
                        <span x-show="!copied">{{ __('loyalty.referral.copy') }}</span>
                        <span x-cloak x-show="copied" role="status">{{ __('loyalty.referral.copied') }}</span>
                    </button>
                    <button type="button" x-cloak x-show="canShare" class="inline-flex min-h-11 items-center rounded-btn border border-primary px-4 py-2 text-sm font-medium text-primary hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                        x-on:click="navigator.share({ url: @js($url) }).catch(() => {})">{{ __('loyalty.referral.share') }}</button>
                </div>
            </div>
        @endforeach

        <ul class="mt-4 flex flex-wrap gap-x-4 gap-y-1 text-sm" data-referral-counts>
            <li>{{ __('loyalty.referral.registered', ['count' => $invite['registered']]) }}</li>
            <li>{{ __('loyalty.referral.rewarded', ['count' => $invite['rewarded']]) }}</li>
            <li>{{ __('loyalty.referral.waiting', ['count' => $invite['waiting']]) }}</li>
        </ul>
        @if ($invite['month_limit'] !== null)
            <p class="mt-2 text-sm text-ink-mid" data-referral-limit>{{ trans_choice('loyalty.referral.month_limit', $invite['month_limit'], ['count' => $invite['month_limit']]) }}</p>
        @endif
        @if ($invite['items']->isNotEmpty())
            <h3 class="mt-4 text-sm font-semibold">{{ __('loyalty.referral.invitations') }}</h3>
            <ul class="mt-1 divide-y divide-line text-sm" data-referral-list>
                @foreach ($invite['items'] as $item)
                    <li class="py-2">{{ __('loyalty.referral.row', ['date' => $item['date'], 'state' => $item['state']]) }}</li>
                @endforeach
            </ul>
        @endif
    @endif
</section>
