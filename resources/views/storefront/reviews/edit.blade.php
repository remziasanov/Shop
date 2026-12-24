{{-- RV-09: edit of an own review. $review (with photos). --}}
@php($reviewSettings = app(\App\Settings\ReviewSettings::class))
<details class="mt-3" data-review-edit>
    <summary class="inline-flex min-h-11 cursor-pointer items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('reviews.cabinet.edit') }}</summary>
    <form method="post" action="{{ route('customer.reviews.update', $review->id) }}" enctype="multipart/form-data" class="mt-3 space-y-4">
        @csrf
        @include('storefront.reviews.fields', [
            'prefix' => 'edit-'.$review->id,
            'rating' => $review->rating,
            'body' => $review->body,
            'photos' => $reviewSettings->photos_enabled,
            'textRequired' => $reviewSettings->text_required,
        ])
        @if ($review->photos->isNotEmpty())
            <fieldset>
                <legend class="text-sm font-medium">{{ __('reviews.cabinet.remove_photos') }}</legend>
                <div class="mt-2 flex flex-wrap gap-3">
                    @foreach ($review->photos as $photo)
                        <label class="flex min-h-11 items-center gap-2">
                            <input type="checkbox" name="remove_photos[]" value="{{ $photo->id }}" class="h-5 w-5">
                            <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($photo->thumb_path) }}" alt="{{ __('reviews.photo_alt') }}" width="64" height="64" loading="lazy" class="h-16 w-16 rounded-tile object-cover">
                        </label>
                    @endforeach
                </div>
            </fieldset>
        @endif
        <x-account.button>{{ __('reviews.cabinet.save') }}</x-account.button>
    </form>
</details>
