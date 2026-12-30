/**
 * Yandex Metrika e-commerce and goals (AN-03…AN-08). The data come from the server: `<script type="application/json"
 * data-ec>` blocks and `shop-ec` events of the Livewire components. Nothing happens on a page without the counter element
 * of storefront/partials/metrika.blade.php, and nothing leaves the browser until the counter is loaded.
 */
const counter = () => document.querySelector('[data-metrika]');
const waitingGoals = [];

const reachGoal = (name) => {
    const element = counter();

    if (element && window.ym && !element.hasAttribute('data-pending')) {
        window.ym(Number(element.dataset.id), 'reachGoal', name);
    } else if (element) {
        waitingGoals.push(name);
    }
};

const push = (ecommerce) => {
    if (counter()?.hasAttribute('data-ecommerce')) {
        window.dataLayer = window.dataLayer || [];
        window.dataLayer.push({ ecommerce });
    }
};

/** AN-10: the same check as in storefront/partials/metrika.blade.php, for a page that printed nothing before the consent. */
const secretReferrer = () => {
    try {
        const from = new URL(document.referrer);
        const uuid = /[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i;
        const plain = (part) => {
            try {
                return decodeURIComponent(part);
            } catch (error) {
                return part;
            }
        };

        return (
            from.origin === location.origin &&
            (uuid.test(plain(from.pathname)) || uuid.test(plain(from.search)) || (/^\/tg(\/start)?$/.test(from.pathname) && from.search !== ''))
        );
    } catch (error) {
        return false;
    }
};

/** AN-03: the consent was given on this page, start the counter without a reload. */
const load = () => {
    const element = counter();

    // window.shopSecretReferrer: see storefront/partials/metrika.blade.php (AN-10).
    if (!element?.hasAttribute('data-pending') || (window.shopSecretReferrer ?? secretReferrer())) {
        return;
    }

    element.removeAttribute('data-pending');
    window.ym =
        window.ym ||
        function (...args) {
            (window.ym.a = window.ym.a || []).push(args);
        };
    window.ym.l = Date.now();

    const script = document.createElement('script');
    script.async = true;
    script.src = 'https://mc.yandex.ru/metrika/tag.js';
    document.head.appendChild(script);

    window.ym(Number(element.dataset.id), 'init', JSON.parse(element.dataset.params));
    waitingGoals.splice(0).forEach(reachGoal);
};

/** The blocks of the page: a product view, the purchase and goals of «Спасибо». Each is read once. */
const readPage = () => {
    document.querySelectorAll('script[data-ec]:not([data-ec-read])').forEach((block) => {
        block.setAttribute('data-ec-read', '');

        try {
            const data = JSON.parse(block.textContent || 'null');

            if (data) {
                push(data);
            }
        } catch (error) {
            // A broken block must not stop the page.
        }

        if (block.dataset.ecGoal) {
            reachGoal(block.dataset.ecGoal);
        }
    });
};

window.addEventListener('shop:consent', load);

// AN-06: the server builds the product; the script only moves it into the data layer.
window.addEventListener('shop-ec', (event) => {
    // `product`, or `products` when one action moved several (the quick order).
    const { action, product, products = product ? [product] : [] } = event.detail?.payload ?? {};

    if (!products.length || !['add', 'remove'].includes(action)) {
        return;
    }

    const entries = products.map((one) => (one.price === undefined ? one : { ...one, price: Number(one.price) }));

    push({ currencyCode: 'RUB', [action]: { products: entries } });
});

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', readPage);
} else {
    readPage();
}
