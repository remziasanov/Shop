<x-mail::message>
# {{ __('b2b.companies.mail.order_subject', ['number' => $number]) }}

{{ __('b2b.companies.notify.company') }}: @mdi($companyName)  
{{ __('b2b.companies.mail.order_buyer') }}: @mdi($buyerName)  
@if ($total !== '')
{{ __('b2b.companies.mail.order_total') }}: @mdi($total)
@endif

<x-mail::button :url="$orderUrl">
{{ __('b2b.companies.mail.order_open') }}
</x-mail::button>
</x-mail::message>
