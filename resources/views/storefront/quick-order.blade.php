@extends('storefront.layouts.app')

@section('title', __('b2b.quick.title'))

@push('head')
    <meta name="robots" content="noindex, follow">
@endpush

@section('content')
    <h1 class="mb-2 text-2xl font-bold md:text-3xl">{{ __('b2b.quick.title') }}</h1>
    <p class="mb-6 text-ink-mid">{{ __('b2b.quick.intro') }}</p>

    {{-- QO-03: a plain form, so that no script and no temporary upload store are needed. --}}
    <form method="POST" action="{{ route('quick-order.file') }}" enctype="multipart/form-data" class="mb-6 rounded-card border border-line p-4" data-quick-order-file>
        @csrf
        <label for="qo-file" class="mb-1 block text-sm font-medium">{{ __('b2b.quick.file_label') }}</label>
        <div class="flex flex-wrap items-center gap-3">
            <input id="qo-file" type="file" name="file" accept=".xlsx,.csv" required
                   @error('file') aria-invalid="true" @enderror aria-describedby="qo-file-hint @error('file') qo-file-error @enderror"
                   class="min-h-11 max-w-full text-sm file:mr-3 file:rounded-btn file:border file:border-line-strong file:bg-surface file:px-4 file:py-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
            <button type="submit" class="inline-flex min-h-11 items-center rounded-btn border border-primary px-4 py-2 font-medium text-primary hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('b2b.quick.upload') }}</button>
        </div>
        <p id="qo-file-hint" class="mt-1 text-xs text-muted">{{ __('b2b.quick.file_hint', ['count' => $fileRows]) }}</p>
        @error('file')
            <p id="qo-file-error" role="alert" class="mt-1 text-sm text-danger">{{ $message }}</p>
        @enderror
        <p class="mt-2 text-sm"><a href="{{ route('quick-order.sample') }}" class="text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('b2b.quick.sample') }}</a></p>
    </form>

    <livewire:storefront.quick-order />
@endsection
