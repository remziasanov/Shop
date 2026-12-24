{{-- RV-16, RV-17: the reviews block of the product page. The summary and first page come from the file cache (RV-21); the form and the state of the viewer are outside it. Nothing at all while reviews are off. $product. --}}
@php($reviewSettings = app(\App\Settings\ReviewSettings::class))
@if ($reviewSettings->enabled && app(\App\Services\Reviews\ReviewEligibility::class)->ageConfirmed($product, request()))
    @php($summary = app(\App\Services\Reviews\ReviewListing::class)->summary($product))
    @php($state = app(\App\Services\Reviews\ReviewEligibility::class)->state($product, request()))
    <section id="reviews" class="mt-10 scroll-mt-24" aria-labelledby="reviews-title" x-data="reviewList(@js(route('reviews.fragment', $product->slug, false)), {{ $summary['more'] ? 'true' : 'false' }})" @keydown.escape.window="photo = null">
        <h2 id="reviews-title" class="text-xl font-semibold">{{ __('reviews.title') }}</h2>

        @if (session('review_status'))
            <p class="mt-3 rounded-btn border border-success-line bg-success-wash px-3 py-2 text-sm text-success-deep" role="status">{{ session('review_status') }}</p>
        @endif
        <div aria-live="assertive" role="alert">
            @if ($errors->hasAny(['review', 'rating', 'body', 'consent', 'photos', 'photos.0', 'photos.1', 'photos.2', 'name', 'email', 'phone']))
                <ul class="mt-3 rounded-btn border border-danger-line bg-danger-wash px-3 py-2 text-sm text-danger-ink">
                    @foreach (array_unique($errors->all()) as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            @endif
        </div>

        @if ($summary['count'] === 0)
            <p class="mt-3 text-muted" data-reviews-empty>{{ __('reviews.empty') }}</p>
        @else
            <div class="mt-3 grid gap-4 sm:grid-cols-[max-content_minmax(0,20rem)] sm:gap-10">
                @php($average = \App\Services\Reviews\ReviewRating::format($summary['sum'], $summary['count']))
                <div>
                    <p class="text-3xl font-bold" data-average>{{ $average }}</p>
                    @include('storefront.reviews.stars', ['filled' => intdiv(\App\Services\Reviews\ReviewRating::tenths($summary['sum'], $summary['count']) + 5, 10), 'label' => __('reviews.stars_average', ['rating' => $average]), 'class' => 'h-5 w-5'])
                    <p class="text-sm text-muted" data-review-count>{{ trans_choice('reviews.count', $summary['count'], ['count' => $summary['count']]) }}</p>
                </div>
                <ul class="text-sm">
                    @foreach ($summary['distribution'] as $stars => $total)
                        <li>
                            <button type="button" @click="filter({{ $stars }})" :aria-pressed="(rating === {{ $stars }}).toString()" class="flex min-h-11 w-full items-center gap-2 text-left focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary md:min-h-7" aria-label="{{ __('reviews.filter_rating', ['rating' => $stars, 'count' => $total]) }}">
                                <span class="w-3 text-right">{{ $stars }}</span>
                                <span class="h-2 flex-1 overflow-hidden rounded-full bg-surface-3"><span class="block h-full bg-accent" style="width: {{ intdiv($total * 100, max(1, $summary['count'])) }}%"></span></span>
                                <span class="w-8 text-right text-muted">{{ $total }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            </div>

            <div class="mt-3 flex flex-wrap items-center gap-3 text-sm">
                <label class="flex min-h-11 items-center gap-2">{{ __('reviews.sort.label') }}
                    <select x-model="sort" @change="reload()" class="min-h-11 rounded-btn border border-line-strong bg-surface px-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                        @foreach (\App\Services\Reviews\ReviewListing::SORTS as $key)
                            <option value="{{ $key }}">{{ __('reviews.sort.'.$key) }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="flex min-h-11 items-center gap-2"><input type="checkbox" x-model="photos" @change="reload()" class="h-5 w-5"> {{ __('reviews.with_photos') }}</label>
                <button type="button" x-cloak x-show="rating" @click="filter(rating)" class="inline-flex min-h-11 items-center text-primary underline">{{ __('reviews.filter_reset') }}</button>
            </div>

            <ul class="divide-y divide-line" x-ref="list" data-review-list>
                @foreach ($summary['items'] as $item)
                    @include('storefront.reviews.item', ['item' => $item])
                @endforeach
            </ul>
            <p class="text-muted" x-cloak x-show="empty">{{ __('reviews.empty_filter') }}</p>
            <button type="button" x-cloak x-show="more" @click="next()" :disabled="busy" class="mt-2 inline-flex min-h-11 items-center rounded-btn border border-line-strong px-4 hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('reviews.more') }}</button>
        @endif

        <div class="mt-6 max-w-xl" data-review-state="{{ $state->kind }}">
            @switch($state->kind)
                @case(\App\Services\Reviews\ReviewViewerState::OWN)
                    <h3 class="mb-2 text-lg font-semibold">{{ __('reviews.cabinet.your_review') }}</h3>
                    @include('storefront.reviews.own', ['review' => $state->review, 'canEdit' => $state->canEdit])
                    @break
                @case(\App\Services\Reviews\ReviewViewerState::FORM)
                @case(\App\Services\Reviews\ReviewViewerState::GUEST_FORM)
                    <h3 class="mb-2 text-lg font-semibold">{{ __('reviews.form.title') }}</h3>
                    @include('storefront.reviews.form', [
                        'action' => route('reviews.store', $product->slug),
                        'prefix' => 'review',
                        'guest' => $state->kind === \App\Services\Reviews\ReviewViewerState::GUEST_FORM,
                        'phoneAllowed' => $state->kind === \App\Services\Reviews\ReviewViewerState::GUEST_FORM && app(\App\Services\Reviews\ReviewGuestConfirmation::class)->phoneAllowed(),
                    ])
                    @break
                @case(\App\Services\Reviews\ReviewViewerState::LOGIN)
                    <p class="text-ink-mid">{{ __($reviewSettings->author_mode === \App\Enums\ReviewAuthorMode::Buyers ? 'reviews.state.buyers_only' : 'reviews.state.login') }}</p>
                    <a href="{{ route('reviews.login', $product->slug) }}" rel="nofollow" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('reviews.state.sign_in') }}</a>
                    @break
                @case(\App\Services\Reviews\ReviewViewerState::NEED_PURCHASE)
                    <p class="text-ink-mid">{{ __('reviews.state.need_purchase') }}</p>
                    @break
                @case(\App\Services\Reviews\ReviewViewerState::NEED_PHONE)
                    <a href="{{ route('customer.profile') }}" class="inline-flex min-h-11 items-center text-primary underline">{{ __('reviews.state.need_phone') }}</a>
                    @break
            @endswitch
        </div>

        {{-- The photo viewer of the reviews. --}}
        <div x-cloak x-show="photo" x-overlay="photo" x-trap.noscroll="photo" class="fixed inset-0 z-50 flex items-center justify-center bg-scrim/90 p-4" role="dialog" aria-modal="true" aria-label="{{ __('reviews.photo_alt') }}" @click.self="photo = null">
            <button type="button" x-ref="close" @click="photo = null" style="top: calc(0.75rem + var(--shop-safe-top)); right: calc(0.75rem + var(--shop-safe-right))" class="absolute flex h-11 w-11 items-center justify-center rounded-full bg-surface/90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-bg" aria-label="{{ __('storefront.gallery.close') }}">
                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 6l12 12M18 6L6 18"/></svg>
            </button>
            <img :src="photo" alt="{{ __('reviews.photo_alt') }}" class="max-h-full max-w-full object-contain">
        </div>
    </section>
@endif
