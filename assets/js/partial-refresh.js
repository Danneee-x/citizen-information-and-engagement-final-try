/**
 * Civentral Admin - Soft Partial Section Refresh
 * Fetches the latest server-rendered data for specific DOM containers without
 * triggering a full page reload or resetting sidebar/scroll/filter state.
 */
(function () {
    function showFallbackToast(type, message) {
        let toast = document.getElementById('partialRefreshToast');
        if (!toast) {
            toast = document.createElement('div');
            toast.id = 'partialRefreshToast';
            document.body.appendChild(toast);
        }
        toast.className = `fixed bottom-5 right-5 z-[10050] px-4 py-3 rounded-xl shadow-lg text-xs font-bold transition-all transform flex items-center gap-2 ${
            type === 'success'
                ? 'bg-emerald-600 text-white shadow-emerald-500/20'
                : type === 'error'
                    ? 'bg-rose-600 text-white shadow-rose-500/20'
                    : 'bg-slate-900 text-white'
        }`;
        toast.textContent = message;
        toast.style.display = 'flex';
        toast.classList.remove('translate-y-10', 'opacity-0');
        clearTimeout(toast._hideTimer);
        toast._hideTimer = setTimeout(function () {
            toast.classList.add('translate-y-10', 'opacity-0');
            setTimeout(function () {
                toast.style.display = 'none';
            }, 250);
        }, 3000);
    }

    window.softRefreshSection = async function softRefreshSection(options) {
        const cfg = options || {};
        const btn = cfg.buttonId ? document.getElementById(cfg.buttonId) : null;
        const icon = cfg.iconId
            ? document.getElementById(cfg.iconId)
            : (btn ? btn.querySelector('i') : null);
        const targetIds = Array.isArray(cfg.targetIds) ? cfg.targetIds : [];
        const label = cfg.label || 'Data';

        if (btn && btn.dataset.refreshing === '1') {
            return;
        }
        if (btn) {
            btn.dataset.refreshing = '1';
            btn.disabled = true;
        }
        if (icon) {
            icon.classList.add('fa-spin');
        }

        try {
            const url = new URL(window.location.href);
            url.searchParams.set('_partial_ts', Date.now().toString());

            const res = await fetch(url.toString(), {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'text/html'
                }
            });

            if (!res.ok) {
                throw new Error('Server returned HTTP ' + res.status);
            }

            const html = await res.text();
            const doc = new DOMParser().parseFromString(html, 'text/html');

            let swappedCount = 0;
            for (const id of targetIds) {
                const nextEl = doc.getElementById(id);
                const curEl = document.getElementById(id);
                if (nextEl && curEl) {
                    curEl.innerHTML = nextEl.innerHTML;
                    swappedCount++;
                }
            }

            if (swappedCount === 0) {
                throw new Error('Updated data container not found.');
            }

            if (typeof cfg.onAfterSwap === 'function') {
                cfg.onAfterSwap(doc);
            }

            if (typeof window.showToast === 'function') {
                window.showToast('success', label + ' refreshed.');
            } else {
                showFallbackToast('success', label + ' refreshed.');
            }
        } catch (err) {
            console.error('Partial refresh error:', err);
            if (typeof cfg.onError === 'function') {
                cfg.onError(err);
            } else if (typeof window.showToast === 'function') {
                window.showToast('error', 'Refresh failed: ' + (err.message || 'Connection error'));
            } else {
                showFallbackToast('error', 'Refresh failed: ' + (err.message || 'Connection error'));
            }
        } finally {
            if (icon) {
                icon.classList.remove('fa-spin');
            }
            if (btn) {
                btn.dataset.refreshing = '0';
                btn.disabled = false;
            }
        }
    };
})();
