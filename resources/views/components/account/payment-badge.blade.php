@props(['status'])
{{-- PS-08: theme tokens only (TH-06). --}}
<span {{ $attributes->class([
    'inline-block rounded-full px-2.5 py-0.5 text-xs font-medium',
    'bg-surface-3 text-ink-soft' => $status === \App\Enums\PaymentStatus::Unpaid,
    'bg-warn-wash text-warn-ink' => $status === \App\Enums\PaymentStatus::Partial,
    'bg-success-wash text-success-ink' => $status === \App\Enums\PaymentStatus::Paid,
    'bg-danger-wash text-danger-ink' => $status === \App\Enums\PaymentStatus::Refunded,
]) }} data-payment-badge="{{ $status->value }}">{{ $status->label() }}</span>
