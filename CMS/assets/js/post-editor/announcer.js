/**
 * 365CMS Editor – eine höfliche Live-Region für alle Editor-Module.
 */

export function createAnnouncer() {
    const region = document.createElement('div');
    region.className = 'visually-hidden';
    region.setAttribute('role', 'status');
    region.setAttribute('aria-live', 'polite');
    region.setAttribute('aria-atomic', 'true');
    document.body.appendChild(region);

    let timer = 0;

    return (message) => {
        const text = String(message ?? '').trim();
        if (text === '') {
            return;
        }

        // Erst leeren, dann setzen – so werden auch identische Meldungen erneut vorgelesen.
        region.textContent = '';
        window.clearTimeout(timer);
        timer = window.setTimeout(() => {
            region.textContent = text;
        }, 80);
    };
}
