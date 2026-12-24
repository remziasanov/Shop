<?php

declare(strict_types=1);

namespace App\Services\Reviews;

use App\Enums\ReviewAuthorMode;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Review;
use App\Services\Access\ViewerContext;
use App\Services\Age\AgeGate;
use App\Services\Age\AgeRestrictionResolver;
use App\Services\PhoneVerification\PhoneVerificationService;
use App\Settings\ReviewSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * RV-02, RV-17: who may write a review of a product the viewer can see. A signed-in customer costs at most two queries
 * (own review; purchase), a guest none. Every POST asks again; the hidden form is no protection.
 */
final class ReviewEligibility
{
    public function __construct(
        private readonly ReviewSettings $settings,
        private readonly ViewerContext $viewer,
        private readonly ReviewPurchases $purchases,
        private readonly ReviewService $reviews,
    ) {}

    public function state(Product $product, Request $request): ReviewViewerState
    {
        if ($this->viewer->isPreview() || Auth::guard('web')->check() || ! $this->ageConfirmed($product, $request)) {
            return new ReviewViewerState(ReviewViewerState::NONE);
        }

        $customer = $this->viewer->customer();

        if ($customer === null) {
            return new ReviewViewerState($this->settings->author_mode === ReviewAuthorMode::VerifiedContact ? ReviewViewerState::GUEST_FORM : ReviewViewerState::LOGIN);
        }

        $own = Review::query()->where('product_id', $product->id)->where('author_key', ReviewKeys::customer($customer))->first();

        if ($own !== null) {
            $own->load('photos');

            return new ReviewViewerState(ReviewViewerState::OWN, $own, $this->reviews->canEdit($own));
        }

        if ($this->needsPhone($customer)) {
            return new ReviewViewerState(ReviewViewerState::NEED_PHONE);
        }

        if ($this->settings->author_mode === ReviewAuthorMode::Buyers && $this->purchases->ofCustomer($customer, $product->id) === null) {
            return new ReviewViewerState(ReviewViewerState::NEED_PURCHASE);
        }

        return new ReviewViewerState(ReviewViewerState::FORM);
    }

    public function needsPhone(Customer $customer): bool
    {
        return $this->settings->require_phone_verified
            && app(PhoneVerificationService::class)->isEnabled()
            && $customer->phone_verified_at === null;
    }

    /** AG: a product behind an unconfirmed age level neither takes nor shows reviews. */
    public function ageConfirmed(Product $product, Request $request): bool
    {
        $gate = app(AgeGate::class);

        if (! $gate->enabled()) {
            return true;
        }

        $level = app(AgeRestrictionResolver::class)->forProduct($product);

        return $level === null || $gate->confirmedAge($request) >= $level->minAge();
    }
}
