{{-- AN-10: the address with the UUID of the request must not reach Metrika. It is replaced by the session address before
     every counter (the hand-pasted ones of SF-84 too), and no referrer is sent from this page. --}}
@section('head_first')
    <meta name="referrer" content="no-referrer">
    <script>if (window.history && history.replaceState) { history.replaceState(history.state, '', @js(route('order.thanks.session', [], false))); }</script>
@endsection

{{-- The counter is allowed on this page (its address is replaced) and the cart counter is plain markup. --}}
@section('metrika_address_replaced', '1')
@section('static_cart', '1')
