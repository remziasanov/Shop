{{-- CO-05: «Покупаю как: себя / компания», in the cabinet and on the checkout step. --}}
<form method="POST" action="{{ route('customer.buying-as') }}" class="mb-4 flex flex-wrap items-end gap-3 rounded-card border border-line p-3" data-buying-as>
    @csrf
    <label class="min-w-0 flex-1">
        <span class="mb-1 block text-sm font-medium">{{ __('b2b.companies.buying_as') }}</span>
        <select name="company" class="min-h-11 w-full rounded-btn border border-line-strong px-3 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
            <option value="">{{ __('b2b.companies.buying_self') }}</option>
            @foreach ($buyingAs['options'] as $id => $name)
                <option value="{{ $id }}" @selected($buyingAs['current'] === $id)>{{ $name }}</option>
            @endforeach
        </select>
    </label>
    <button type="submit" class="min-h-11 rounded-btn border border-primary px-4 text-sm font-medium text-primary hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('b2b.companies.buying_apply') }}</button>
</form>
