<x-mail::message>
# {{ __('b2b.companies.mail.invite_title') }}

{{ __('b2b.companies.mail.invite_shop') }}: @mdi($shopName)  
{{ __('b2b.companies.mail.invite_company') }}: @mdi($companyName)  
{{ __('b2b.companies.mail.invite_role') }}: @mdi($roleName)

{{ __('b2b.companies.mail.invite_text', ['days' => \App\Services\Customers\Companies\CompanyInvitationService::TTL_DAYS]) }}

<x-mail::button :url="$acceptUrl">
{{ __('b2b.companies.mail.invite_open') }}
</x-mail::button>
</x-mail::message>
