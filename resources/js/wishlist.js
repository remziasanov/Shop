// Favorites (WL-05, D-220): the server renders the same heart buttons for everyone; this module marks them.
// A guest reads the `shop_wl` cookie (no request), a signed-in customer asks /favorites/state at most once in
// 5 minutes and keeps the list in sessionStorage, marked with `data-wl-owner` so another account never reuses it.

const root = document.documentElement;
const mode = root.dataset.wl;
const owner = root.dataset.wlOwner || '';
const STORE = 'shop_wl_state';
const COOKIE = 'shop_wl';
const TTL = 5 * 60 * 1000;

let ids = new Set();
let ready = false;
let scheduled = false;
const busy = new Set();

const readStore = () => {
    try {
        const data = JSON.parse(sessionStorage.getItem(STORE));

        return data && data.owner === owner && Array.isArray(data.ids) ? data : null;
    } catch (error) {
        return null;
    }
};

const writeStore = (list) => {
    try {
        sessionStorage.setItem(STORE, JSON.stringify({ ids: list, at: Date.now(), owner }));
    } catch (error) {
        // Private mode: the list is asked again on the next page.
    }
};

const clearStore = () => {
    try {
        sessionStorage.removeItem(STORE);
    } catch (error) {
        // Nothing to clear.
    }
};

const cookie = (name) => {
    const match = document.cookie.match(new RegExp(`(?:^|; )${name}=([^;]*)`));

    return match ? match[1] : '';
};

// The same validity rules as App\Services\Wishlist\WishlistCookie.
const guestIds = () => {
    const raw = cookie(COOKIE);

    if (raw.length > 600 || !/^[0-9.]*$/.test(raw)) {
        return [];
    }

    const parts = raw.split('.').filter(Boolean);

    if (parts.length > 50) {
        return [];
    }

    // Longer digit runs are no ids.
    const list = parts.filter((part) => part.length <= 18).map(Number).filter((id) => id > 0);

    return [...new Set(list)];
};

// Writes only what differs, so the observer below does not react to its own changes forever.
const apply = () => {
    scheduled = false;

    if (!ready) {
        return;
    }

    document.querySelectorAll('[data-wl-id]').forEach((button) => {
        const pressed = String(ids.has(Number(button.dataset.wlId)));

        if (button.getAttribute('aria-pressed') !== pressed) {
            button.setAttribute('aria-pressed', pressed);
        }

        if (button.hidden) {
            button.hidden = false;
        }
    });

    document.querySelectorAll('[data-wl-count]').forEach((counter) => {
        const text = ids.size > 0 ? String(ids.size) : '';

        if (counter.textContent !== text) {
            counter.textContent = text;
        }

        if (counter.hidden !== (ids.size === 0)) {
            counter.hidden = ids.size === 0;
        }
    });
};

const schedule = () => {
    if (!scheduled) {
        scheduled = true;
        queueMicrotask(apply);
    }
};

const use = (list) => {
    ids = new Set(list.map(Number));
    ready = true;
    apply();
};

const load = async (force = false) => {
    if (mode === 'guest') {
        clearStore();
        use(guestIds());

        return;
    }

    const stored = readStore();

    if (stored) {
        use(stored.ids);

        if (!force && Date.now() - stored.at < TTL) {
            return;
        }
    }

    try {
        const response = await fetch('/favorites/state', {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });

        // Signed out meanwhile (a restored page, another tab): nothing of the customer stays.
        if (response.status === 204) {
            clearStore();
            use([]);

            return;
        }

        if (response.status === 200) {
            const data = await response.json();
            writeStore(data.ids);
            use(data.ids);

            return;
        }
    } catch (error) {
        // Offline: the buttons still work, the server answers each click with the real list.
    }

    if (!ready) {
        use([]);
    }
};

let toastTimer = null;

const fail = (message) => {
    const toast = document.querySelector('[data-wl-toast]');

    if (!toast) {
        return;
    }

    const text = toast.querySelector('[role="status"]');
    text.textContent = message || toast.dataset.error;
    text.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => {
        text.hidden = true;
    }, 5000);
};

// /favorites: a removed card leaves the list at once; the page reloads when it was the last one shown.
const dropCard = (button) => {
    const card = button.closest('[data-wl-refresh] [data-card-grid] > li');

    if (!card) {
        return;
    }

    card.hidden = true;

    if (!card.parentElement.querySelector(':scope > li:not([hidden])')) {
        window.location.reload();
    }
};

const toggle = async (id, button) => {
    if (busy.has(id)) {
        return;
    }

    busy.add(id);

    try {
        const response = await fetch('/favorites/toggle', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': decodeURIComponent(cookie('XSRF-TOKEN')),
            },
            body: JSON.stringify({ product_id: id }),
        });
        const data = await response.json().catch(() => ({}));

        if (!response.ok || !Array.isArray(data.ids)) {
            // Only the texts of the shop are shown (limit, throttle), never a framework error message.
            fail([422, 429].includes(response.status) ? data.message : '');

            return;
        }

        if (mode === 'customer') {
            writeStore(data.ids);
        }

        use(data.ids);
        const texts = document.querySelector('[data-announcer]')?.dataset;
        window.shopAnnounce?.(data.added === false ? texts?.wlRemoved : texts?.wlAdded);

        if (data.added === false) {
            dropCard(button);
        }
    } catch (error) {
        fail('');
    } finally {
        busy.delete(id);
    }
};

if (mode === 'guest' || mode === 'customer') {
    document.addEventListener('click', (event) => {
        const button = event.target.closest?.('button[data-wl-id]');

        if (button) {
            event.preventDefault();
            toggle(Number(button.dataset.wlId), button);
        }
    });

    // Cards inserted later (fragments, Livewire) and attributes reset by a Livewire morph get the state again.
    new MutationObserver(schedule).observe(document.body, {
        childList: true,
        subtree: true,
        attributes: true,
        attributeFilter: ['hidden', 'aria-pressed'],
    });

    // A page restored by «Назад» keeps its old state.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            load();
        }
    });

    load(document.querySelector('[data-wl-refresh]') !== null);
} else {
    clearStore();
}
