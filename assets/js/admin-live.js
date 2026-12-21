(function () {
    'use strict';

    const regions = Array.from(document.querySelectorAll('[data-live-region]'));
    if (!regions.length) return;

    const host = document.querySelector('.admin-topbar-right')
        || document.querySelector('.audit-panel-header, .service-page-intro, .user-page-intro')
        || document.querySelector('.admin-main');
    const indicator = document.createElement('span');
    indicator.className = 'admin-live-indicator';
    indicator.setAttribute('role', 'status');
    indicator.textContent = 'Live · 5 detik';
    if (host) host.prepend(indicator);

    let pending = false;
    let stopped = false;
    let timer;

    function setStatus(message, offline) {
        indicator.textContent = message;
        indicator.classList.toggle('is-offline', offline);
    }

    async function refresh() {
        if (pending || stopped || document.hidden || document.querySelector('.modal.show')) return;
        pending = true;
        try {
            const response = await fetch(window.location.href, {
                cache: 'no-store',
                headers: { 'Accept': 'text/html' }
            });
            if (response.redirected) {
                stopped = true;
                window.clearInterval(timer);
                setStatus('Sesi berakhir · muat ulang', true);
                return;
            }
            if (!response.ok) throw new Error('Pembaruan gagal');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const updates = regions.map(function (region) {
                const fresh = page.querySelector('[data-live-region="' + region.dataset.liveRegion + '"]');
                if (!fresh) throw new Error('Data halaman tidak tersedia');
                return [region, fresh.innerHTML];
            });
            updates.forEach(function (update) {
                if (update[0].innerHTML !== update[1]) update[0].innerHTML = update[1];
            });
            setStatus('Live · 5 detik', false);
        } catch (error) {
            setStatus('Terputus · mencoba lagi', true);
        } finally {
            pending = false;
        }
    }

    timer = window.setInterval(refresh, 5000);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) refresh();
    });
    window.addEventListener('online', refresh);
    refresh();
})();
