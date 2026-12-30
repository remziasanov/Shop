// TZ section 45.10 (AX): behaviour for keyboard and screen reader users that changes nothing on the screen:
// announcements (AX-09), focus after a removed element (AX-06), buttons that wait for the server (AX-09) and the
// keyboard of the drop-down menus (AX-06).

const announcer = () => document.querySelector('[data-announcer]');

/** The open modal window on top (the highest z-index, then the later one in the document). */
const openDialog = () => {
    const depth = (element) => Number.parseInt(window.getComputedStyle(element).zIndex, 10) || 0;

    return [...document.querySelectorAll('[role="dialog"][aria-modal="true"]')]
        .filter((element) => element.getClientRects().length > 0)
        .sort((a, b) => depth(a) - depth(b))
        .pop();
};

/** An announced text stays this long: later a screen reader would find an old message in the region. */
const ANNOUNCEMENT_LIFETIME = 5000;

const pending = new WeakMap();
const watchedDialogs = new WeakSet();

const clearRegion = (region) => {
    (pending.get(region) ?? []).forEach(clearTimeout);
    pending.delete(region);
    region.textContent = '';
};

/** Clears the region of a window once the window is no longer shown, so that the next opening starts empty. */
const clearOnClose = (dialog) => {
    if (watchedDialogs.has(dialog) || !window.IntersectionObserver) {
        return;
    }

    watchedDialogs.add(dialog);
    new IntersectionObserver(() => {
        const region = dialog.querySelector('[data-dialog-live]');

        if (region && dialog.getClientRects().length === 0) {
            clearRegion(region);
        }
    }).observe(dialog);
};

/**
 * Writes into the polite (or urgent) live region of the layout; cleared first so that a repeated text is read. While a
 * modal window is open the rest of the page is `aria-hidden` (x-trap.inert), so the text goes to the region of the window.
 */
window.shopAnnounce = (text, urgent = false) => {
    const dialog = openDialog();
    const inDialog = dialog?.querySelector('[data-dialog-live]');
    const region = inDialog ?? announcer()?.querySelector(urgent ? '[data-announce-urgent]' : '[data-announce-polite]');

    if (!region || !text) {
        return;
    }

    clearRegion(region);

    if (inDialog) {
        clearOnClose(dialog);
    }

    pending.set(region, [
        setTimeout(() => {
            region.textContent = text;
        }, 60),
        setTimeout(() => clearRegion(region), 60 + ANNOUNCEMENT_LIFETIME),
    ]);
};

/** The figures and results of the page that are announced when they change: label => text. */
const watched = () => {
    const found = new Map();

    document.querySelectorAll('[data-announce-change]').forEach((element) => {
        // What stands in a live region is read by that region already.
        if (element.getClientRects().length === 0 || element.closest('[role="alert"], [role="status"], [aria-live]')) {
            return;
        }

        const label = element.dataset.announceChange;
        const text = element.textContent.replace(/\s+/g, ' ').trim();

        if (text !== '') {
            const before = found.get(label);

            found.set(label, before === undefined ? text : before.includes(text) ? before : `${before}, ${text}`);
        }
    });

    return found;
};

let known = new Map();
let timer = null;

const announceChanges = () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const current = watched();
        const changed = [...current].filter(([label, text]) => known.get(label) !== text).map(([label, text]) => `${label}: ${text}`);

        known = current;
        window.shopAnnounce(changed.join('. '));
    }, 100);
};

document.addEventListener('DOMContentLoaded', () => {
    known = watched();

    const loaded = document.querySelector('[data-announce-load]');

    if (loaded) {
        const text = loaded.textContent.replace(/\s+/g, ' ').trim();

        setTimeout(() => window.shopAnnounce(`${loaded.dataset.announceLoad}: ${text}`), 600);
    }
});

document.addEventListener('livewire:init', () => {
    window.Livewire.hook('commit', ({ succeed, fail }) => {
        // A button that waits for the server is disabled and would drop the keyboard focus: remember it (AX-09). It is not
        // marked busy here: the focused button may not be the sender, and Livewire marks the sender itself (data-loading).
        const button = document.activeElement instanceof HTMLButtonElement ? document.activeElement : null;

        const done = () => {
            setTimeout(() => {
                if (button?.isConnected && !button.disabled && document.activeElement === document.body) {
                    button.focus({ preventScroll: true });
                }
            }, 30);
        };

        succeed(() => {
            done();
            announceChanges();
        });
        fail(done);
    });
});

/**
 * AX-06: a click on `data-focus-after="<selector>"` removes its own element; the focus then goes to the next element of
 * that selector, or to the first of `data-focus-fallback`, or to the page heading, not to the top of the document.
 */
document.addEventListener('click', (event) => {
    const source = event.target.closest?.('[data-focus-after]');

    if (!source) {
        return;
    }

    const selector = source.dataset.focusAfter;
    // The box stays when its button goes: its own field comes first among the fallbacks.
    const box = source.closest('[data-promo-box], [data-certificate-box]');
    const index = [...document.querySelectorAll(selector)].indexOf(source);

    const observer = new MutationObserver(() => {
        if (source.isConnected) {
            return;
        }

        observer.disconnect();
        setTimeout(() => {
            const left = [...document.querySelectorAll(selector)].filter((item) => item.getClientRects().length > 0);
            let target = left[Math.min(Math.max(index, 0), left.length - 1)]
                ?? box?.querySelector('[data-focus-fallback]')
                ?? document.querySelector('[data-focus-fallback]');

            if (!target) {
                target = document.querySelector('main h1');
                target?.setAttribute('tabindex', '-1');
            }

            // The promo code field stands in a collapsed block.
            target?.closest('details')?.setAttribute('open', '');
            target?.focus();
        }, 30);
    });

    observer.observe(document.body, { childList: true, subtree: true });
    setTimeout(() => observer.disconnect(), 8000);
});

/*
 * AX-06: whether the latest choice (a click or a changed field) was made with the keyboard. It is taken at the gesture
 * itself: a key pressed later, while the filters wait to apply or a banner saves, does not turn a mouse choice into a
 * keyboard one.
 */
let byKeyboard = false;
let choiceByKeyboard = false;

document.addEventListener('keydown', () => (byKeyboard = true), true);
document.addEventListener('pointerdown', () => (byKeyboard = false), true);
document.addEventListener('click', () => (choiceByKeyboard = byKeyboard), true);
document.addEventListener('change', () => (choiceByKeyboard = byKeyboard), true);

/** Focuses the page heading (or the content) where the keyboard would otherwise be left at the top of the document. */
const focusHeading = () => {
    const target = document.querySelector('main h1') ?? document.getElementById('content');
    target?.setAttribute('tabindex', '-1');
    target?.focus({ preventScroll: true });
};

/** AX-06: a banner closed from the keyboard takes its focused button along: the focus moves to the page heading. */
window.shopLeaveBanner = (banner) => {
    if (choiceByKeyboard && banner?.contains(document.activeElement)) {
        focusHeading();
    }
};

/** The simple cookie banner is gone: so is its skip link. */
window.addEventListener('shop:consent', () => {
    window.shopLeaveBanner(document.getElementById('cookie-banner'));
    document.querySelector('[data-cookie-skip]')?.remove();
});

/**
 * AX-06: the catalog filters apply by loading the page again. A choice made with the keyboard keeps the focus on the same
 * control; after a pointer nothing moves.
 */
const FILTER_FOCUS = 'shop-filter-focus';

/** A selector that finds the same control of the filter form on the next page. */
const filterSelector = (control) => {
    if (control.id) {
        return `#${CSS.escape(control.id)}`;
    }

    if (!control.name) {
        return '#filters-panel [type="submit"]';
    }

    const value = ['checkbox', 'radio'].includes(control.type) ? `[value="${CSS.escape(control.value)}"]` : '';

    return `#filters-panel [name="${CSS.escape(control.name)}"]${value}`;
};

document.addEventListener('submit', (event) => {
    const form = event.target;
    const control = document.activeElement;

    // The sort select above the grid submits the same form.
    if (form.id !== 'filters-panel' || !choiceByKeyboard || !(form.contains(control) || control?.id === 'sort-top')) {
        return;
    }

    try {
        window.sessionStorage.setItem(FILTER_FOCUS, JSON.stringify({ path: new URL(form.action).pathname, selector: filterSelector(control) }));
    } catch (error) {
        // No storage: the focus stays where the browser puts it.
    }
});

const restoreFilterFocus = () => {
    let saved = null;

    try {
        saved = JSON.parse(window.sessionStorage.getItem(FILTER_FOCUS));
        window.sessionStorage.removeItem(FILTER_FOCUS);
    } catch (error) {
        return;
    }

    if (!saved || saved.path !== window.location.pathname || document.activeElement !== document.body) {
        return;
    }

    const control = document.querySelector(saved.selector);

    // Attribute filters stand in folded blocks.
    for (let block = control?.closest('details'); block; block = block.parentElement?.closest('details')) {
        block.open = true;
    }

    control?.focus();

    // The control is gone or hidden (a phone keeps the filters in a closed window).
    if (!control || document.activeElement !== control) {
        focusHeading();
    }
};

document.addEventListener('alpine:initialized', () => setTimeout(restoreFilterFocus, 50));

/** Cycles through the items with the arrow keys; Home and End jump to the ends. */
const step = (items, key) => {
    const at = items.indexOf(document.activeElement);
    const next = { ArrowDown: at + 1, ArrowRight: at + 1, ArrowUp: at - 1, ArrowLeft: at - 1, Home: 0, End: items.length - 1 }[key];

    if (next !== undefined) {
        items[(next + items.length) % items.length]?.focus();
    }
};

document.addEventListener('alpine:init', () => {
    const Alpine = window.Alpine;

    /** The account menu of the header (a button and a list): arrows walk the items, Esc returns to the button. */
    Alpine.data('dropdownMenu', () => ({
        open: false,

        items() {
            return [...this.$root.querySelectorAll(':scope li a, :scope li button')];
        },

        onKey(event) {
            if (event.key === 'Escape' && this.open) {
                this.open = false;
                this.$root.querySelector('[aria-haspopup]')?.focus();
                event.stopPropagation();
            } else if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
                event.preventDefault();
                const wasOpen = this.open;
                this.open = true;
                this.$nextTick(() => (wasOpen ? step(this.items(), event.key) : this.items()[event.key === 'ArrowUp' ? this.items().length - 1 : 0]?.focus()));
            }
        },
    }));

    /**
     * A category of the desktop menu with sub-categories (the list is shown by CSS on hover and focus). Space or the
     * down arrow enters the list, arrows walk it, Esc hides it and returns to the category (data-closed, app.css).
     */
    Alpine.data('flyoutMenu', () => ({
        open: false,
        closed: false,

        leave(event) {
            if (!this.$root.contains(event.relatedTarget)) {
                this.open = false;
                this.closed = false;
            }
        },

        onKey(event) {
            const parent = this.$root.firstElementChild;
            // Scoped: the category stands in the <ul> of the menu, so a plain 'ul a' would match its own link too.
            const items = [...this.$root.querySelectorAll(':scope > ul a')];

            if (event.key === 'Escape') {
                parent.focus();
                this.closed = true;
                this.open = false;
            } else if (event.target === parent && (event.key === 'ArrowDown' || event.key === ' ')) {
                event.preventDefault();
                this.closed = false;
                this.open = true;
                this.$nextTick(() => items[0]?.focus());
            } else if (event.target !== parent && ['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
                event.preventDefault();
                step(items, event.key);
            }
        },
    }));
});
