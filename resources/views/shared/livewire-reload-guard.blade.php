{{-- D-212: a tab left open during a deploy sends a Livewire snapshot the new release rejects with 404 (memo.origin / memo.route). The first such failure reloads the page once; a repeat within 30 s on the same page (a real 404, e.g. a deleted model) shows the normal Livewire error. Shared by the storefront, the Mini App and the admin panel. --}}
<script>
(function () {
    var WINDOW_MS = 30000;
    var key = 'shop:lw-reload:' + window.location.pathname;

    function register() {
        window.Livewire.interceptRequest(function (ctx) {
            ctx.onError(function (event) {
                if (!event.response || event.response.status !== 404) {
                    return;
                }

                try {
                    var last = parseInt(window.sessionStorage.getItem(key) || '0', 10) || 0;
                    var now = Date.now();

                    if (now - last < WINDOW_MS) {
                        return;
                    }

                    window.sessionStorage.setItem(key, String(now));
                } catch (e) {
                    // No sessionStorage (private mode): never reload without the loop guard.
                    return;
                }

                event.preventDefault();
                window.location.reload();
            });
        });
    }

    if (window.Livewire && typeof window.Livewire.interceptRequest === 'function') {
        register();
    } else {
        document.addEventListener('livewire:init', register);
    }
})();
</script>
