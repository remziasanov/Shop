@extends('storefront.layouts.app')

@section('content')
    <div class="mx-auto w-full max-w-3xl py-6">
        <p class="text-sm"><a href="{{ route('account') }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('account.index.title') }}</a></p>
        <h1 class="mt-2 text-2xl font-bold md:text-3xl">{{ __('b2b.companies.title') }}</h1>
        <p class="mt-1 text-sm text-ink-mid">{{ __('b2b.companies.lead') }}</p>
        <div class="mt-4">
            <x-account.errors />
        </div>

        @if ($companies === [])
            <p class="mt-4 text-ink-mid" data-no-companies>{{ __('b2b.companies.empty') }}</p>
        @else
            <ul class="mt-4 grid gap-3" data-companies>
                @foreach ($companies as $item)
                    <li>
                        <a href="{{ route('customer.companies.show', $item->companyId) }}" class="block break-words rounded-card border border-line p-4 hover:border-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                            <span class="block font-semibold">{{ $item->name }}</span>
                            <span class="block text-sm text-ink-mid">{{ $item->role->label() }} · {{ __('b2b.companies.fields.inn') }} {{ $item->inn }}@if ($item->archived) · {{ __('b2b.companies.in_archive') }}@endif @if ($item->blocked) · {{ __('b2b.companies.blocked') }}@endif</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($pending->isNotEmpty())
            <ul class="mt-4 text-sm text-ink-mid" data-pending-companies>
                @foreach ($pending as $row)
                    <li class="break-words">{{ $row->company?->name }} — {{ __('b2b.companies.statuses.pending_approval') }}</li>
                @endforeach
            </ul>
        @endif

        <section class="mt-8" aria-labelledby="add-company">
            <h2 id="add-company" class="mb-3 text-lg font-semibold">{{ __('b2b.companies.add') }}</h2>
            <form method="POST" action="{{ route('customer.companies.store') }}" class="space-y-4" novalidate>
                @csrf
                <x-account.field prefix="co" name="name" :label="__('account.company.fields.name')" autocomplete="organization" maxlength="255" />
                <x-account.field prefix="co" name="inn" :label="__('account.company.fields.inn')" inputmode="numeric" maxlength="12" :hint="__('account.company.inn_hint')" />
                <x-account.field prefix="co" name="kpp" :label="__('account.company.fields.kpp')" :required="false" maxlength="9" :hint="__('account.company.kpp_hint')" />
                <x-account.field prefix="co" name="ogrn" :label="__('account.company.fields.ogrn')" :required="false" inputmode="numeric" maxlength="15" :hint="__('account.company.ogrn_hint')" />
                <x-account.field prefix="co" name="legal_address" :label="__('account.company.fields.legal_address')" autocomplete="street-address" maxlength="1000" />
                <x-account.button>{{ __('b2b.companies.add') }}</x-account.button>
            </form>
        </section>
    </div>
@endsection
