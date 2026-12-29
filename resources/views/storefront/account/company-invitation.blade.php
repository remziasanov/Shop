@extends('storefront.layouts.app')

{{-- The address holds the token of the invitation: the next page must not see it as its referrer. --}}
@push('head')
    <meta name="referrer" content="no-referrer">
@endpush

@section('content')
    <x-account.card :title="__('b2b.companies.invitation.title')">
        <x-account.errors />
        @if ($member === null)
            <p data-invitation-invalid>{{ __('b2b.companies.errors.invitation_invalid') }}</p>
        @else
            <p class="break-words" data-invitation>{{ __('b2b.companies.invitation.lead', ['company' => $member->company?->name, 'role' => $member->role->label()]) }}</p>
            @if ($signedIn)
                <form method="POST" action="{{ route('customer.company.invitation.accept', $token) }}" class="mt-4">
                    @csrf
                    <x-account.button>{{ __('b2b.companies.invitation.accept') }}</x-account.button>
                </form>
            @else
                <p class="mt-3 text-sm text-ink-mid">{{ __('b2b.companies.invitation.sign_in_first') }}</p>
                <p class="mt-3 flex flex-wrap gap-4">
                    <a href="{{ route('customer.login') }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('account.login.title') }}</a>
                    @if ($registrationEnabled)
                        <a href="{{ route('customer.register') }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('account.register.title') }}</a>
                    @endif
                </p>
            @endif
        @endif
    </x-account.card>
@endsection
