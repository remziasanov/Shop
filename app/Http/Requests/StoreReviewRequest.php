<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\ReviewAuthorMode;
use App\Services\Reviews\ReviewData;
use App\Services\Reviews\ReviewPhotos;
use App\Services\Reviews\ReviewText;
use App\Settings\ReviewSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * RV-06…RV-08: the review form (product page, order link, code page, cabinet edit). Only rating, text, consent, photos,
 * and for a guest the name and a contact are read; anything else a client sends is ignored.
 *
 * Which fields apply follows the route: the consent is asked when a review is written (not on an edit or on the code
 * page, where it was given already), the guest fields only on the product page form of a guest.
 */
class StoreReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $this->merge(['body' => ReviewText::clean($this->input('body'))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $settings = app(ReviewSettings::class);
        $rules = [];

        if (! $this->routeIs('reviews.confirm.store')) {
            $rules['rating'] = ['required', 'integer', 'min:1', 'max:5'];
            $rules['body'] = [$settings->text_required ? 'required' : 'nullable', 'string', ...($settings->text_required ? ['min:10'] : []), 'max:'.ReviewText::MAX_LENGTH];
        } else {
            $rules['code'] = ['nullable', 'string', 'max:10'];
        }

        if ($this->routeIs('reviews.store', 'reviews.order.store')) {
            $rules['consent'] = ['accepted'];
        }

        if ($this->routeIs('reviews.order.store')) {
            $rules['product_id'] = ['required', 'integer'];
        }

        // A guest is asked for a name and a contact only where guests may write (RV-02).
        if ($this->routeIs('reviews.store') && $this->user('customer') === null && $settings->author_mode === ReviewAuthorMode::VerifiedContact) {
            $rules['name'] = ['required', 'string', 'min:2', 'max:60'];
            $rules['email'] = ['nullable', 'string', 'email', 'max:190'];
            $rules['phone'] = ['nullable', 'string', 'max:30'];
        }

        if ($settings->photos_enabled) {
            $rules['photos'] = ['nullable', 'array', 'max:'.ReviewPhotos::MAX_PER_REVIEW];
            // The type is read from the content, never from the name (RV-07).
            $rules['photos.*'] = ['file', 'max:5120', 'mimetypes:image/jpeg,image/png,image/webp'];
        }

        if ($this->routeIs('customer.reviews.update')) {
            $rules['remove_photos'] = ['nullable', 'array'];
            $rules['remove_photos.*'] = ['integer'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return (array) __('reviews.form.attributes');
    }

    public function reviewData(): ReviewData
    {
        $validated = $this->validated();
        $photos = array_values(array_filter((array) ($validated['photos'] ?? []), fn (mixed $file): bool => $file instanceof UploadedFile));

        return new ReviewData(
            (int) ($validated['rating'] ?? 0),
            $validated['body'] ?? null,
            $photos,
            array_map('intval', array_values((array) ($validated['remove_photos'] ?? []))),
        );
    }

    protected function getRedirectUrl(): string
    {
        $url = parent::getRedirectUrl();

        // The message stands in the reviews block, not at the top of the product page.
        return $this->routeIs('reviews.store') ? strtok($url, '#').'#reviews' : $url;
    }
}
