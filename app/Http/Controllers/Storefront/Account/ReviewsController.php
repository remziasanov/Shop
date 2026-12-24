<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront\Account;

use App\Enums\ReviewRequestConsent;
use App\Exceptions\ReviewException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\RendersAccountPages;
use App\Http\Requests\StoreReviewRequest;
use App\Models\Customer;
use App\Models\Review;
use App\Services\Reviews\ReviewCabinet;
use App\Services\Reviews\ReviewRequests;
use App\Services\Reviews\ReviewService;
use App\Services\Reviews\ReviewSubmitLimit;
use App\Settings\ReviewSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * «Мои отзывы» (RV-22): the customer's reviews with edit and delete, the products waiting for a rating and the reminder
 * switch. A review of someone else is a 404.
 */
class ReviewsController extends Controller
{
    use RendersAccountPages;

    public function index(Request $request, ReviewCabinet $cabinet, ReviewService $service, ReviewSettings $settings): View
    {
        $customer = $this->currentCustomer($request);
        $reviews = $cabinet->reviews($customer);

        return $this->page('reviews', __('reviews.cabinet.title'), [
            'reviews' => $reviews,
            'editable' => $reviews->filter(fn (Review $review): bool => $service->canEdit($review))->pluck('id')->all(),
            'waiting' => $cabinet->waiting($customer),
            'reminders' => $settings->requests_enabled,
            // RV-27: without a choice of their own the switch shows what the mode of the shop does.
            'remind' => $customer->review_requests ?? $this->reminderDefault($settings),
        ]);
    }

    public function update(StoreReviewRequest $request, int $review, ReviewService $service): RedirectResponse
    {
        $customer = $this->currentCustomer($request);
        $model = $this->own($customer, $review);

        try {
            ReviewSubmitLimit::hit($request->ip());
            $service->update($model, $customer, $request->reviewData());
        } catch (ReviewException $e) {
            abort_if($e->status === 404, 404);
            abort_if($e->status === 429, 429, $e->getMessage());

            return back()->withErrors(['review' => $e->getMessage()]);
        }

        return back()->with('review_status', __('reviews.cabinet.saved'));
    }

    public function destroy(Request $request, int $review, ReviewService $service): RedirectResponse
    {
        $customer = $this->currentCustomer($request);
        $service->delete($this->own($customer, $review), $customer);

        return back()->with('review_status', __('reviews.cabinet.deleted'));
    }

    public function reminders(Request $request, ReviewRequests $requests, ReviewSettings $settings): RedirectResponse
    {
        abort_unless($settings->requests_enabled, 404);
        $customer = $this->currentCustomer($request);
        $on = $request->boolean('remind');

        // Saving the default untouched is not a choice: no consent and no refusal is stored.
        if ($customer->review_requests !== null || $on !== $this->reminderDefault($settings)) {
            $requests->setCustomerChoice($customer, $on);
        }

        return back()->with('review_status', __('reviews.cabinet.saved'));
    }

    private function reminderDefault(ReviewSettings $settings): bool
    {
        return $settings->request_consent === ReviewRequestConsent::OptOut;
    }

    private function own(Customer $customer, int $id): Review
    {
        return Review::query()->where('customer_id', $customer->id)->findOrFail($id);
    }
}
