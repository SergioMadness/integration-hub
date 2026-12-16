export function initDashboard() {
    const dashboard = document.getElementById('workflow-dashboard');
    if (!dashboard) { return; }
    const url = new URL(dashboard.dataset.url, window.location.href);
    const monitoring = dashboard.hasAttribute('data-monitoring');
    const timezone = monitoring ? null : Intl.DateTimeFormat().resolvedOptions().timeZone;
    if (timezone) { url.searchParams.set('timezone', timezone); }
    const error = document.getElementById('dashboard-refresh-error');
    let content = dashboard.querySelector('[data-dashboard-content]');
    let loading = false;
    async function refresh() {
        if (loading || document.hidden) { return; }
        loading = true;
        try {
            const response = await fetch(url, {
                headers: {'X-Requested-With': 'XMLHttpRequest'},
                signal: AbortSignal.timeout(12000),
            });
            if (!response.ok || response.redirected) { throw new Error(); }
            const html = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = html.body.firstElementChild;
            if (!next?.matches('[data-dashboard-content]')) { throw new Error(); }
            const focusedLink = content.contains(document.activeElement) ? document.activeElement.href : null;
            const positions = new Map([...content.querySelectorAll('[data-scroll-region]')].map(el =>
                [el.dataset.scrollRegion, [el.scrollLeft, el.scrollTop]]));
            content.replaceWith(next);
            content = next;
            content.querySelectorAll('[data-scroll-region]').forEach(el => {
                const position = positions.get(el.dataset.scrollRegion);
                if (position) { el.scrollTo(...position); }
            });
            if (focusedLink) {
                [...content.querySelectorAll('a')].find(link => link.href === focusedLink)?.focus({preventScroll: true});
            }
            error.hidden = true;
        } catch {
            error.hidden = false;
        } finally {
            loading = false;
        }
    }
    if (timezone && timezone !== content.dataset.timezone) { refresh(); }
    window.setInterval(refresh, monitoring ? 30000 : 15000);
    document.addEventListener('visibilitychange', refresh);
}
