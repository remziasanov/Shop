@foreach ($orders as $order)
    <tr>
        <td class="nowrap">{{ $order->number }}</td>
        <td class="nowrap">{{ $order->created_at?->format('d.m.Y H:i') }}</td>
        <td>{{ $order->type->label() }}</td>
        <td>{{ $order->status->label($order->type) }}</td>
        <td class="num">{{ $money($order->total) }}</td>
        @if ($withPayment)
            <td>{{ $order->type === \App\Enums\OrderType::Inquiry ? '—' : $order->payment_status->label() }}</td>
        @endif
        @if ($withTracking)
            <td>{{ $order->tracking_number ?? '—' }}</td>
        @endif
    </tr>
@endforeach
