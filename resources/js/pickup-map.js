// PP-08 (D-314): the map of pickup points, loaded only after «Показать на карте». The script address comes from the
// page (a constant of the server); the points come from the shop, not from a delivery service.
// Written against the JavaScript API of Yandex Maps 2.1 and not verified with a real key.

const TIMEOUT_MS = 8000;

let loading = null;

const escapeHtml = (value) => String(value).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

function loadApi(src) {
    if (window.ymaps) {
        return Promise.resolve(window.ymaps);
    }

    loading ??= new Promise((resolve, reject) => {
        const script = document.createElement('script');
        const fail = () => {
            loading = null;
            script.remove();
            reject(new Error('map unavailable'));
        };
        const timer = setTimeout(fail, TIMEOUT_MS);

        script.src = src;
        script.async = true;
        script.onerror = () => {
            clearTimeout(timer);
            fail();
        };
        script.onload = () => {
            if (!window.ymaps) {
                clearTimeout(timer);
                fail();

                return;
            }

            window.ymaps.ready(() => {
                clearTimeout(timer);
                resolve(window.ymaps);
            }, fail);
        };
        document.head.append(script);
    });

    return loading;
}

export async function mount(element, choose) {
    const canvas = element.querySelector('[data-map-canvas]');

    try {
        const response = await fetch(element.dataset.points, { headers: { Accept: 'application/json' } });

        if (!response.ok) {
            throw new Error('points unavailable');
        }

        const { points } = await response.json();
        const ymaps = await loadApi(element.dataset.script);

        if (!element.isConnected || points.length === 0) {
            throw new Error('nothing to show');
        }

        const map = new ymaps.Map(canvas, { center: [Number(points[0].lat), Number(points[0].lon)], zoom: 12, controls: ['zoomControl'] });

        for (const point of points) {
            const mark = new ymaps.Placemark([Number(point.lat), Number(point.lon)], {
                hintContent: escapeHtml(point.name),
                balloonContentHeader: escapeHtml(point.name),
                balloonContentBody: `${escapeHtml(point.address)}<br>${escapeHtml(point.work)}`,
            });

            mark.events.add('click', () => choose(point.id));
            map.geoObjects.add(mark);
        }
    } catch {
        canvas.remove();
        element.querySelector('[data-map-error]')?.classList.remove('hidden');
    }
}
