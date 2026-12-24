{{-- RV-27: the refusal of reminders. $state: ask (the button), off (refused, with a way back), on (turned back on), none (nothing to store the refusal by). --}}
@extends('storefront.layouts.app')

@section('content')
    <x-account.card :title="__('reviews.unsubscribe.title')" :lead="__('reviews.unsubscribe.'.$state)">
        @if ($action !== null)
            <form method="post" action="{{ $action }}">
                @csrf
                <x-account.button :variant="$state === 'ask' ? 'primary' : 'secondary'">{{ __($state === 'ask' ? 'reviews.unsubscribe.button' : 'reviews.unsubscribe.undo') }}</x-account.button>
            </form>
        @endif
    </x-account.card>
@endsection
