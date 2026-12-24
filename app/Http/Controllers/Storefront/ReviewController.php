<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\StorefrontSection;
use App\Exceptions\FormGuardException;
use App\Exceptions\ReviewException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreReviewRequest;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Review;
use App\Services\Access\ViewerContext;
use App\Services\Customers\EmailNormalizer;
use App\Services\Reviews\ReviewAuthor;
use App\Services\Reviews\ReviewData;
use App\Services\Reviews\ReviewEligibility;
use App\Services\Reviews\ReviewGuestConfirmation;
use App\Services\Reviews\ReviewListing;
use App\Services\Reviews\ReviewOrderPage;
use App\Services\Reviews\ReviewRequests;
use App\Services\Reviews\ReviewService;
use App\Services\Reviews\ReviewViewerState;
use App\Services\Sales\FormGuard;
use App\Services\Seo\SeoMeta;
use App\Support\AtomicRateLimiter;
use App\Support\ClientIpKey;
use App\Support\TelegramMode;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;

/**
 * Reviews on the storefront (TZ section 38): the plain form of the product page, the code page of a guest, the fragment
 * of further pages, the signed page of an order and the refusal of reminders. Every rule is checked here again.
 */
class ReviewController extends Controller
{
    public const PER_MINUTE = 5;

    public function __construct(
        private readonly ViewerContext $viewer,
        private readonly ReviewService $reviews,
        private readonly ReviewEligibility $eligibility,
        private readonly ReviewGuestConfirmation $confirmation,
    ) {}

    /** RV-18: a further page or another sort order as an HTML fragment. */
    public function index(Request $request, string $slug, ReviewListing $listing): Response
    {
        $product = $this->product($slug);
        abort_unless($this->eligibility->ageConfirmed($product, $request), 404);

        $sort = in_array($request->query('sort'), ReviewListing::SORTS, true) ? (string) $request->query('sort') : 'new';
        $rating = in_array($request->query('rating'), ['1', '2', '3', '4', '5'], true) ? (int) $request->query('rating') : null;
        $photos = $request->query('photos') === '1';
        $page = $request->query('page');
        $page = is_string($page) && ctype_digit($page) ? max(1, min(1000, (int) $page)) : 1;

        return response()->view('storefront.product.reviews-page', [
            'result' => $listing->page($product, $sort, $rating, $photos, $page),
            'product' => $product,
            'page' => $page,
        ])->header('X-Robots-Tag', 'noindex');
    }

    public function store(StoreReviewRequest $request, string $slug, FormGuard $guard): RedirectResponse|Response
    {
        $product = $this->product($slug);
        $state = $this->eligibility->state($product, $request);
        abort_if($state->kind === ReviewViewerState::NONE || $state->kind === ReviewViewerState::LOGIN, 403);

        try {
            // Every submit counts, also a refused one.
            $this->assertRate($request);
        } catch (ReviewException $e) {
            return $this->tooMany($e->getMessage());
        }

        if ($state->kind === ReviewViewerState::OWN) {
            return $this->back($product, __('reviews.errors.already'));
        }

        abort_unless($state->mayCreate(), 403);

        try {
            $guard->checkSpam($request->input('website'), $request->input('form_token'));
            $data = $request->reviewData();

            if ($state->kind === ReviewViewerState::GUEST_FORM) {
                $this->confirmation->start(
                    $request->session(), $product,
                    (string) $request->validated('name'), $request->validated('email'), $request->validated('phone'),
                    $data, (string) $request->ip(),
                );

                return redirect()->route('reviews.confirm', $product->slug);
            }

            /** @var Customer $customer */
            $customer = $this->viewer->customer();
            $review = $this->reviews->create($product, ReviewAuthor::customer($customer), $data, (string) $request->ip());
        } catch (FormGuardException|ReviewException $e) {
            return $this->failed($request, $product, $e);
        }

        return $this->thanks($product, $review);
    }

    public function confirm(Request $request, string $slug): View|RedirectResponse
    {
        $product = $this->product($slug);
        $draft = $this->confirmation->draft($request->session(), $product);

        if ($draft === null) {
            return redirect()->to(route('product.show', $product->slug).'#reviews');
        }

        return view('storefront.reviews.confirm', [
            'product' => $product,
            'draft' => $draft,
            'verified' => $this->confirmation->isVerified($draft),
            'seo' => new SeoMeta(title: __('reviews.confirm.title'), robots: 'noindex,nofollow'),
        ]);
    }

    public function confirmStore(StoreReviewRequest $request, string $slug): RedirectResponse|Response
    {
        $product = $this->product($slug);
        $draft = $this->confirmation->draft($request->session(), $product);
        abort_if($draft === null, 404);
        abort_unless($this->eligibility->state($product, $request)->kind === ReviewViewerState::GUEST_FORM, 403);

        try {
            $this->assertRate($request);
            $draft = $this->confirmation->verify($request->session(), $draft, (string) $request->input('code'), (string) $request->ip());
            $author = ReviewAuthor::guest(
                $draft['name'],
                $draft['channel'] === 'email' ? $draft['contact'] : null,
                $draft['channel'] === 'phone' ? $draft['contact'] : null,
            );
            abort_if($author === null, 404);
            $photos = $request->reviewData()->photos;
            $review = $this->reviews->create($product, $author, new ReviewData($draft['rating'], $draft['body'], $photos), (string) $request->ip());
        } catch (ReviewException $e) {
            if ($e->status === 429) {
                return $this->tooMany($e->getMessage());
            }

            if ($e->status === 409) {
                $this->confirmation->forget($request->session());

                return $this->back($product, $e->getMessage());
            }

            return redirect()->route('reviews.confirm', $product->slug)->withErrors(['review' => $e->getMessage()]);
        }

        $this->confirmation->forget($request->session());

        return $this->thanks($product, $review);
    }

    public function resend(Request $request, string $slug): RedirectResponse|Response
    {
        $product = $this->product($slug);
        $draft = $this->confirmation->draft($request->session(), $product);
        abort_if($draft === null, 404);

        try {
            $this->confirmation->resend($request->session(), $draft, (string) $request->ip());
        } catch (ReviewException $e) {
            return $e->status === 429 ? $this->tooMany($e->getMessage()) : redirect()->route('reviews.confirm', $product->slug)->withErrors(['review' => $e->getMessage()]);
        }

        return redirect()->route('reviews.confirm', $product->slug)->with('review_status', __('reviews.confirm.resent'));
    }

    /** RV-17: «sign in to leave a review», returning to the reviews block. */
    public function login(string $slug): RedirectResponse
    {
        $product = $this->product($slug);
        session()->put('url.intended', route('product.show', $product->slug).'#reviews');

        return redirect()->route('customer.login');
    }

    /** RV-04: the products of a guest's completed order; names and photos only, nothing about the order itself. */
    public function order(Request $request, string $uuid, ReviewOrderPage $page): Response
    {
        $order = $this->signedOrder($request, $uuid, $page);
        $open = $page->openProducts($order);

        return response()->view('storefront.reviews.order', [
            'products' => $page->products($order),
            'open' => $open->pluck('id')->all(),
            'action' => $request->getRequestUri(),
            'seo' => new SeoMeta(title: __('reviews.order.title'), robots: 'noindex,nofollow'),
        ])->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function orderStore(StoreReviewRequest $request, string $uuid, ReviewOrderPage $page): RedirectResponse|Response
    {
        $order = $this->signedOrder($request, $uuid, $page);
        $product = $page->openProducts($order)->firstWhere('id', (int) $request->validated('product_id'));
        $back = redirect()->to($request->getRequestUri());

        if ($product === null) {
            return $back->withErrors(['review' => __('reviews.errors.already')]);
        }

        $author = $this->orderAuthor($order);
        abort_if($author === null || $this->viewer->isPreview() || auth('web')->check(), 404);

        try {
            app(FormGuard::class)->checkSpam($request->input('website'), $request->input('form_token'));
            $this->assertRate($request);
            $review = $this->reviews->create($product, $author, $request->reviewData(), (string) $request->ip());
        } catch (FormGuardException|ReviewException $e) {
            if ($e instanceof ReviewException && $e->status === 429) {
                return $this->tooMany($e->getMessage());
            }

            return $back->withInput($request->except('photos'))->withErrors(['review' => $e->getMessage()]);
        }

        return $back->with('review_status', __($review->status->value === 'published' ? 'reviews.thanks.published' : 'reviews.thanks.pending'));
    }

    /** RV-27: the link of a message only shows the button, so a mail scanner that opens it changes nothing. */
    public function unsubscribePage(Request $request, string $uuid): Response
    {
        $this->reminderOrder($request, $uuid);

        return $this->reminderPage('ask', $request->getRequestUri());
    }

    /** RV-27: refuses — the button of the page and the one-click POST of a mail client (RFC 8058). */
    public function unsubscribe(Request $request, string $uuid, ReviewRequests $requests): Response
    {
        $order = $this->reminderOrder($request, $uuid);
        $requests->refuse($order);

        return $this->reminderPage('off', URL::signedRoute('reviews.resubscribe', ['uuid' => $order->uuid]));
    }

    public function resubscribe(Request $request, string $uuid, ReviewRequests $requests): Response
    {
        $order = $this->reminderOrder($request, $uuid);
        $requests->accept($order);

        return $this->reminderPage('on', null);
    }

    /**
     * @param  'ask'|'off'|'on'  $state
     */
    private function reminderPage(string $state, ?string $action): Response
    {
        return response()->view('storefront.reviews.unsubscribe', [
            'state' => $state,
            'action' => $action,
            'seo' => new SeoMeta(title: __('reviews.unsubscribe.title'), robots: 'noindex,nofollow'),
        ])->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private function reminderOrder(Request $request, string $uuid): Order
    {
        abort_unless($request->hasValidSignature(), 403);

        return Order::withTrashed()->where('uuid', $uuid)->firstOrFail();
    }

    private function signedOrder(Request $request, string $uuid, ReviewOrderPage $page): Order
    {
        abort_unless($request->hasValidSignature(), 404);
        $order = $page->order($uuid);
        abort_if($order === null, 404);

        return $order;
    }

    /** RV-04: the signed-in buyer writes under the account, anyone else as the contact of the order. */
    private function orderAuthor(Order $order): ?ReviewAuthor
    {
        $customer = $this->viewer->customer();

        if ($customer !== null && ($order->customer_id === $customer->id
            || ($order->customer_id === null && EmailNormalizer::normalize($order->customer_email) === EmailNormalizer::normalize($customer->email)))) {
            return ReviewAuthor::customer($customer, $order);
        }

        return ReviewAuthor::ofOrder($order);
    }

    private function product(string $slug): Product
    {
        $this->viewer->requireSection(StorefrontSection::Catalog);

        return Product::query()->storefront()->where('slug', $slug)->firstOrFail();
    }

    /** RV-08: five submits a minute from an address and, in the Mini App, from a Telegram account. */
    private function assertRate(Request $request): void
    {
        $keys = ['review-submit:'.ClientIpKey::of($request->ip())];

        if (($telegram = TelegramMode::telegramUserId()) !== null) {
            $keys[] = 'review-submit:tg:'.$telegram;
        }

        $refused = false;

        foreach ($keys as $key) {
            $refused = AtomicRateLimiter::hit($key, 60) > self::PER_MINUTE || $refused;
        }

        if ($refused) {
            throw new ReviewException(__('reviews.errors.throttled'), 429);
        }
    }

    private function tooMany(string $message): Response
    {
        abort(429, $message);
    }

    private function failed(Request $request, Product $product, FormGuardException|ReviewException $e): RedirectResponse|Response
    {
        if ($e instanceof ReviewException && $e->status === 429) {
            return $this->tooMany($e->getMessage());
        }

        return redirect()->to(route('product.show', $product->slug).'#reviews')
            ->withInput($request->except(['photos', 'code']))
            ->withErrors(['review' => $e->getMessage()]);
    }

    private function back(Product $product, string $message): RedirectResponse
    {
        return redirect()->to(route('product.show', $product->slug).'#reviews')->with('review_status', $message);
    }

    private function thanks(Product $product, Review $review): RedirectResponse
    {
        return $this->back($product, __($review->status->value === 'published' ? 'reviews.thanks.published' : 'reviews.thanks.pending'));
    }
}
