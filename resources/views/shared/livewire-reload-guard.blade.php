{{-- D-212: a tab left open during a deploy sends a Livewire snapshot the new release rejects with 404 (memo.origin / memo.route). The first such failure reloads the page once; a flag in sessionStorage is cleared only by a successful Livewire update, so a lasting 404 (also under a wire:poll) shows the normal Livewire error instead of reloading in a loop. If the user changed a field since the page loaded, the reload is confirmed first. Shared by the storefront, the Mini App and the admin panel. --}}
<script>
(function () {
    var key = 'shop:lw-reload:' + window.location.pathname;
    var dirty = false;
    // A page load that began right after a guarded reload never reloads again, even if another component's update
    // succeeds meanwhile and clears the flag (one component may keep answering 404 while a poll works).
    var startedAfterReload = false;

    try {
        startedAfterReload = window.sessionStorage.getItem(key) !== null;
    } catch (e) {
        // No sessionStorage: the reload below is never attempted either.
    }
    var dirtyMessage = @js(__('shop.reload_guard.dirty_confirm'));

    function markDirty(event) {
        var el = event.target;

        if (event.isTrusted && el && /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName)) {
            dirty = true;
        }
    }

    document.addEventListener('input', markDirty, true);
    document.addEventListener('change', markDirty, true);

    function register() {
        window.Livewire.interceptRequest(function (ctx) {
            ctx.onSuccess(function () {
                try {
                    window.sessionStorage.removeItem(key);
                } catch (e) {
                    // No sessionStorage: nothing to clear.
                }
            });

            ctx.onError(function (event) {
                if (!event.response || event.response.status !== 404 || startedAfterReload) {
                    return;
                }

                try {
                    if (window.sessionStorage.getItem(key) !== null) {
                        return;
                    }

                    window.sessionStorage.setItem(key, '1');
                } catch (e) {
                    // No sessionStorage (private mode): never reload without the loop guard.
                    return;
                }

                if (dirty && !window.confirm(dirtyMessage)) {
                    // Declined: keep the page and the typed text (the flag stays, so no second question until an update
                    // succeeds); Livewire shows its normal error.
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
