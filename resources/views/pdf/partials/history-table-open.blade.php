<table class="grid">
    <thead>
    <tr>
        <th>{{ __('pdf.history.number') }}</th>
        <th>{{ __('pdf.history.date') }}</th>
        <th>{{ __('pdf.history.type') }}</th>
        <th>{{ __('pdf.history.status') }}</th>
        <th class="num">{{ __('pdf.history.total') }}</th>
        @if ($withPayment)
            <th>{{ __('pdf.history.payment') }}</th>
        @endif
        @if ($withTracking)
            <th>{{ __('pdf.history.tracking_number') }}</th>
        @endif
    </tr>
    </thead>
    <tbody>
