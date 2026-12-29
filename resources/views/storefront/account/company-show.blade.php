@extends('storefront.layouts.app')

@section('content')
    <div class="mx-auto w-full max-w-3xl py-6">
        <p class="text-sm"><a href="{{ route('customer.company') }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('b2b.companies.title') }}</a></p>
        <h1 class="mt-2 break-words text-2xl font-bold md:text-3xl">{{ $company->name }}</h1>
        <p class="mt-1 text-sm text-ink-mid" data-my-role>{{ __('b2b.companies.your_role', ['role' => $membership->role->label()]) }}</p>
        @if ($company->archived_at !== null)
            <p class="mt-1 text-sm text-ink-mid" data-company-archived>{{ __('b2b.companies.in_archive') }}</p>
        @endif
        @if ($company->is_blocked)
            <p class="mt-1 text-sm text-danger" data-company-blocked>{{ __('b2b.companies.blocked') }}</p>
        @endif
        <div class="mt-4">
            <x-account.errors />
        </div>

        <section aria-labelledby="requisites">
            <h2 id="requisites" class="mb-3 text-lg font-semibold">{{ __('b2b.companies.requisites') }}</h2>
            @if ($manages)
                <form method="POST" action="{{ route('customer.companies.update', $company->id) }}" class="space-y-4" novalidate>
                    @csrf
                    <x-account.field prefix="ce" name="name" :label="__('account.company.fields.name')" :value="$company->name" autocomplete="organization" maxlength="255" />
                    <x-account.field prefix="ce" name="inn" :label="__('account.company.fields.inn')" :value="$company->inn" inputmode="numeric" maxlength="12" :hint="__('account.company.inn_hint')" />
                    <x-account.field prefix="ce" name="kpp" :label="__('account.company.fields.kpp')" :value="$company->kpp" :required="false" maxlength="9" :hint="__('account.company.kpp_hint')" />
                    <x-account.field prefix="ce" name="ogrn" :label="__('account.company.fields.ogrn')" :value="$company->ogrn" :required="false" inputmode="numeric" maxlength="15" :hint="__('account.company.ogrn_hint')" />
                    <x-account.field prefix="ce" name="legal_address" :label="__('account.company.fields.legal_address')" :value="$company->legal_address" autocomplete="street-address" maxlength="1000" />
                    <x-account.button>{{ __('account.company.save') }}</x-account.button>
                </form>
            @else
                <dl class="grid gap-x-8 gap-y-2 text-sm sm:grid-cols-[max-content_1fr]">
                    @foreach (['name' => $company->name, 'inn' => $company->inn, 'kpp' => $company->kpp, 'ogrn' => $company->ogrn, 'legal_address' => $company->legal_address] as $key => $value)
                        @if (filled($value))
                            <dt class="text-muted">{{ __('account.company.fields.'.$key) }}</dt>
                            <dd class="break-words font-medium">{{ $value }}</dd>
                        @endif
                    @endforeach
                </dl>
            @endif
        </section>

        <section class="mt-8" aria-labelledby="members">
            <h2 id="members" class="mb-3 text-lg font-semibold">{{ __('b2b.companies.members') }}</h2>
            <ul class="divide-y divide-line rounded-card border border-line" data-members>
                @foreach ($members as $member)
                    <li class="space-y-3 p-3 text-sm">
                        @if ($member->status === \App\Enums\CompanyMemberStatus::Invited)
                            <p class="break-all font-medium">{{ $member->invited_email }}</p>
                            <p class="text-ink-mid">{{ $member->role->label() }} · {{ $member->invite_expires_at?->isFuture() ? __('b2b.companies.statuses.invited') : __('b2b.companies.statuses.expired') }}</p>
                        @else
                            <p class="break-words"><span class="font-medium">{{ $member->customer?->name }}</span> <span class="break-all text-ink-mid">{{ $member->customer?->email }}</span></p>
                            <p class="text-ink-mid">{{ $member->role->label() }}@if ($member->status === \App\Enums\CompanyMemberStatus::PendingApproval) · {{ __('b2b.companies.statuses.pending_approval') }}@endif @if ($company->customer_id !== null && $company->customer_id === $member->customer_id) · {{ __('b2b.companies.primary') }}@endif</p>
                        @endif

                        @if ($manages)
                            @if ($member->status !== \App\Enums\CompanyMemberStatus::Invited)
                                <form method="POST" action="{{ route('customer.companies.member', [$company->id, $member->id]) }}" class="flex flex-wrap items-end gap-3">
                                    @csrf
                                    <label class="block">
                                        <span class="mb-1 block text-xs text-muted">{{ __('b2b.companies.fields.role') }}<span class="sr-only">: {{ $member->customer?->name }}</span></span>
                                        <select name="role" class="min-h-11 rounded-btn border border-line-strong px-3 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                                            @foreach ($roles as $value => $label)
                                                <option value="{{ $value }}" @selected($member->role->value === $value)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <label class="block">
                                        <span class="mb-1 block text-xs text-muted">{{ __('b2b.companies.fields.order_limit') }}<span class="sr-only">: {{ $member->customer?->name }}</span></span>
                                        <input type="text" name="order_limit" value="{{ $member->order_limit }}" inputmode="decimal" maxlength="20" class="min-h-11 w-36 rounded-btn border border-line-strong px-3 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                                    </label>
                                    <label class="flex min-h-11 items-center gap-2">
                                        <input type="checkbox" name="sees_all_orders" value="1" @checked($member->sees_all_orders) class="h-4 w-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                                        <span>{{ __('b2b.companies.fields.sees_all_orders') }}<span class="sr-only">: {{ $member->customer?->name }}</span></span>
                                    </label>
                                    <x-account.button variant="secondary">{{ __('b2b.companies.save_member') }}<span class="sr-only">: {{ $member->customer?->name }}</span></x-account.button>
                                </form>
                            @endif
                            <div class="flex flex-wrap gap-3">
                                @if ($member->status === \App\Enums\CompanyMemberStatus::Active && $member->customer_id !== $me && $member->customer_id !== $company->customer_id)
                                    <form method="POST" action="{{ route('customer.companies.transfer', [$company->id, $member->id]) }}">
                                        @csrf
                                        <x-account.button variant="secondary">{{ __('b2b.companies.transfer') }}<span class="sr-only">: {{ $member->customer?->name }}</span></x-account.button>
                                    </form>
                                @endif
                                @if ($member->customer_id !== $me)
                                    <form method="POST" action="{{ route('customer.companies.remove', [$company->id, $member->id]) }}">
                                        @csrf
                                        <x-account.button variant="secondary">{{ __('b2b.companies.remove') }}<span class="sr-only">: {{ $member->customer?->name ?? $member->invited_email }}</span></x-account.button>
                                    </form>
                                @endif
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>

        @if ($manages)
            <section class="mt-8" aria-labelledby="invite">
                <h2 id="invite" class="mb-3 text-lg font-semibold">{{ __('b2b.companies.invite') }}</h2>
                @if (! $verified)
                    <p class="text-sm text-ink-mid" data-invite-unverified>{{ __('b2b.companies.errors.verify_first') }}</p>
                @else
                    <form method="POST" action="{{ route('customer.companies.invite', $company->id) }}" class="space-y-4" novalidate>
                        @csrf
                        <x-account.field prefix="ci" name="email" type="email" :label="__('b2b.companies.fields.email')" autocomplete="off" maxlength="190" />
                        <label class="block">
                            <span class="mb-1 block text-sm font-medium">{{ __('b2b.companies.fields.role') }}</span>
                            <select name="role" class="min-h-11 w-full rounded-btn border border-line-strong px-3 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                                @foreach ($roles as $value => $label)
                                    <option value="{{ $value }}" @selected(old('role', 'buyer') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <x-account.button>{{ __('b2b.companies.send_invite') }}</x-account.button>
                    </form>
                @endif
            </section>

            <section class="mt-8" aria-labelledby="notify">
                <h2 id="notify" class="mb-3 text-lg font-semibold">{{ __('b2b.companies.notifications') }}</h2>
                <form method="POST" action="{{ route('customer.companies.notify', $company->id) }}" class="flex flex-wrap items-center gap-3">
                    @csrf
                    <label class="flex min-h-11 items-center gap-2 text-sm">
                        <input type="checkbox" name="notify_on_orders" value="1" @checked($membership->notifyOnOrders) class="h-4 w-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                        <span>{{ __('b2b.companies.fields.notify_on_orders') }}</span>
                    </label>
                    <x-account.button variant="secondary">{{ __('b2b.companies.save_notify') }}</x-account.button>
                </form>
            </section>

            <section class="mt-8 flex flex-wrap gap-3 border-t border-line pt-6" aria-label="{{ __('b2b.companies.archive_block') }}">
                <form method="POST" action="{{ route('customer.companies.archive', $company->id) }}">
                    @csrf
                    <input type="hidden" name="archived" value="{{ $company->archived_at === null ? 1 : 0 }}">
                    <x-account.button variant="secondary">{{ __($company->archived_at === null ? 'b2b.companies.archive' : 'b2b.companies.restore') }}</x-account.button>
                </form>
                @if ($deletable)
                    <form method="POST" action="{{ route('customer.companies.destroy', $company->id) }}">
                        @csrf
                        <x-account.button variant="secondary">{{ __('b2b.companies.delete') }}</x-account.button>
                    </form>
                @endif
            </section>
        @endif

        <form method="POST" action="{{ route('customer.companies.leave', $company->id) }}" class="mt-6">
            @csrf
            <x-account.button variant="secondary">{{ __('b2b.companies.leave') }}</x-account.button>
        </form>
    </div>
@endsection
