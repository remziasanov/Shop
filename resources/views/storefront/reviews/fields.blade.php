{{-- The rating, text and photo fields of the review forms. $prefix: unique id prefix; $rating, $body: current values; $photos: bool; $textRequired: bool. --}}
<fieldset>
    <legend class="mb-1 text-sm font-medium">{{ __('reviews.form.rating') }} <span class="text-danger" aria-hidden="true">*</span></legend>
    <div class="flex flex-wrap gap-2">
        @for ($i = 1; $i <= 5; $i++)
            <label class="flex min-h-11 min-w-11 cursor-pointer items-center justify-center gap-1 rounded-btn border border-line-strong px-3 has-[:checked]:border-primary has-[:checked]:bg-surface-3 has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-primary">
                <input type="radio" name="rating" value="{{ $i }}" required @checked((int) $rating === $i) class="sr-only" aria-label="{{ __('reviews.stars_of', ['rating' => $i]) }}">
                <span aria-hidden="true">{{ $i }}</span>
                <svg class="h-4 w-4 text-accent" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 1.5l2.6 5.5 5.9.8-4.3 4.1 1.1 5.9-5.3-2.9-5.3 2.9 1.1-5.9-4.3-4.1 5.9-.8z"/></svg>
            </label>
        @endfor
    </div>
</fieldset>
<div>
    <label for="{{ $prefix }}-body" class="mb-1 block text-sm font-medium">{{ __('reviews.form.body') }}
        @if ($textRequired)<span class="text-danger" aria-hidden="true">*</span>@else<span class="font-normal text-muted">{{ __('storefront_sales.fields.optional') }}</span>@endif
    </label>
    <textarea id="{{ $prefix }}-body" name="body" rows="4" maxlength="2000" @if ($textRequired) required @endif class="w-full rounded-btn border border-line-strong px-3 py-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ $body }}</textarea>
</div>
@if ($photos)
    <div>
        <label for="{{ $prefix }}-photos" class="mb-1 block text-sm font-medium">{{ __('reviews.form.photos') }}</label>
        <input id="{{ $prefix }}-photos" type="file" name="photos[]" multiple accept="image/jpeg,image/png,image/webp" class="block w-full text-sm file:mr-3 file:min-h-11 file:rounded-btn file:border file:border-line-strong file:bg-surface file:px-3">
        <p class="mt-1 text-xs text-muted">{{ __('reviews.form.photos_hint') }}</p>
    </div>
@endif
