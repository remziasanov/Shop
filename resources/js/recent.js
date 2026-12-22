// «Вы недавно смотрели» (RL-07, D-224): the last 12 product ids live in localStorage only. The block asks for the
// cards when it comes near the viewport; ids the server does not return (hidden, removed) are forgotten.

const KEY = 'shop_rv';
const MAX = 12;
const SHOWN = 8;

const read = () => {
    try {
        const list = JSON.parse(localStorage.getItem(KEY));

        return Array.isArray(list) ? [...new Set(list.filter((id) => Number.isSafeInteger(id) && id > 0))].slice(0, MAX) : [];
    } catch (error) {
        return [];
    }
};

const write = (list) => {
    try {
        localStorage.setItem(KEY, JSON.stringify(list.slice(0, MAX)));
    } catch (error) {
        // Private mode: nothing is remembered.
    }
};

const current = Number(document.querySelector('[data-rv-current]')?.dataset.rvCurrent || 0);

if (current > 0) {
    write([current, ...read().filter((id) => id !== current)]);
}

const load = async (block, ids) => {
    try {
        const response = await fetch(`${block.dataset.rvUrl}?ids=${ids.join(',')}`, {
            headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
        });

        // A refusal (throttle, feature off) says nothing about the products: the list stays.
        if (!response.ok) {
            return;
        }

        const template = document.createElement('template');
        template.innerHTML = await response.text();
        const fragment = template.content.querySelector('[data-rv-found]');

        if (!fragment) {
            return;
        }

        const found = new Set(fragment.dataset.rvFound.split(',').map(Number));
        write(read().filter((id) => !ids.includes(id) || found.has(id)));

        const cards = fragment.querySelectorAll('[data-card-grid] > li');

        if (cards.length === 0) {
            return;
        }

        cards.forEach((card, index) => index >= SHOWN && card.remove());
        block.querySelector('[data-rv-cards]').replaceChildren(fragment);
        block.querySelector('[data-rv-body]').hidden = false;
    } catch (error) {
        // Offline: the block stays empty.
    }
};

document.querySelectorAll('[data-rv]').forEach((block) => {
    const exclude = Number(block.dataset.rvExclude || 0);
    const ids = read().filter((id) => id !== exclude);

    if (ids.length === 0) {
        return;
    }

    if (!('IntersectionObserver' in window)) {
        load(block, ids);

        return;
    }

    const observer = new IntersectionObserver((entries) => {
        if (entries.some((entry) => entry.isIntersecting)) {
            observer.disconnect();
            load(block, ids);
        }
    }, { rootMargin: '300px' });

    observer.observe(block.querySelector('[data-rv-sentinel]'));
});
