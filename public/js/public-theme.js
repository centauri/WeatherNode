/* Public preferences only: deliberately independent of the admin's "theme" key. */
(() => {
    'use strict';
    const root = document.documentElement;
    if (!root.hasAttribute('data-public-theme')) return;
    const key = 'weathernode.public.color-mode';
    const paletteKey = 'weathernode.public.palette';
    const layoutKey = 'weathernode.public.layout';
    const modes = ['light', 'dark', 'system'];
    const layouts = ['standard', 'compact', 'dashboard'];
    // Only shells that render data-default-layout take part; login, embed and error pages keep their own layout.
    const layoutEnabled = root.hasAttribute('data-default-layout');
    const defaultLayout = layouts.includes(root.dataset.defaultLayout) ? root.dataset.defaultLayout : 'standard';
    // Dashboard (kiosk) only fits on pages built for it; elsewhere the preference stays stored but renders as standard.
    const dashboardCapable = root.hasAttribute('data-layout-dashboard');
    const defaultMode = modes.includes(root.dataset.defaultColorMode) ? root.dataset.defaultColorMode : 'dark';
    const defaultBase = root.dataset.publicTheme;
    let config = {};
    try { config = JSON.parse(document.getElementById('public-theme-config')?.textContent || '{}'); } catch { /* Older cached pages have no palette configuration. */ }
    const defaultPalette = config.defaultPalette || defaultBase;
    const palettes = config.palettes || {};
    const permitted = value => Object.hasOwn(palettes, value);
    const system = window.matchMedia('(prefers-color-scheme: dark)');
    const read = name => { try { return localStorage.getItem(name); } catch { return null; } };
    const persist = (name, value) => {
        try {
            if (value === 'default') localStorage.removeItem(name);
            else localStorage.setItem(name, value);
        } catch { /* Denied storage still allows changes in the current page. */ }
    };
    const readPalette = (clearInvalid = false) => {
        const value = read(paletteKey);
        if (permitted(value)) return value;
        // Clear revoked choices on page load. An older tab must not erase a newly offered choice.
        if (clearInvalid && value !== null) persist(paletteKey, 'default');
        return 'default';
    };
    const readLayout = () => { const value = read(layoutKey); return layouts.includes(value) ? value : 'default'; };
    let preference = modes.includes(read(key)) ? read(key) : 'default';
    let palettePreference = readPalette(true);
    let layoutPreference = layoutEnabled ? readLayout() : 'default';
    if (layoutEnabled) {
        // ?layout= lets a TV or tablet be bookmarked straight into a layout. It wins over the stored choice.
        const params = new URLSearchParams(window.location.search);
        const requested = params.get('layout');
        if (requested !== null) {
            const valid = requested === 'default' || layouts.includes(requested);
            if (valid) { layoutPreference = requested; persist(layoutKey, requested); }
            // Strip the parameter once the choice is safely stored; with blocked storage the URL stays the carrier.
            if (!valid || readLayout() === layoutPreference) {
                params.delete('layout');
                const query = params.toString();
                try { history.replaceState(history.state, '', window.location.pathname + (query ? '?' + query : '') + window.location.hash); } catch { /* Opaque origins cannot rewrite the address. */ }
            }
        }
    }

    function apply() {
        const mode = preference === 'default' ? defaultMode : preference;
        const resolved = mode === 'system' ? (system.matches ? 'dark' : 'light') : mode;
        const palette = palettePreference === 'default' ? defaultPalette : palettePreference;
        root.dataset.publicTheme = palettePreference === 'default' ? defaultBase : palettes[palette];
        root.toggleAttribute('data-custom-theme', palette === 'custom');
        root.dataset.colorMode = resolved;
        root.classList.toggle('dark', resolved === 'dark');
        root.style.colorScheme = resolved;
        const layout = layoutPreference === 'default' ? defaultLayout : layoutPreference;
        const effectiveLayout = layout === 'dashboard' && !dashboardCapable ? 'standard' : layout;
        if (layoutEnabled) root.dataset.layout = effectiveLayout;
        document.querySelectorAll('[data-public-theme-select]').forEach(select => { select.value = preference; });
        document.querySelectorAll('[data-public-palette-select]').forEach(select => { select.value = palettePreference; });
        document.querySelectorAll('[data-public-layout-select]').forEach(select => { select.value = layoutPreference; });
        const meta = document.querySelector('meta[name="theme-color"]');
        if (meta) meta.content = getComputedStyle(root).getPropertyValue('--wn-browser-color').trim();
        window.dispatchEvent(new CustomEvent('weathernode:theme-change', { detail: { mode: resolved, preference, palette, palettePreference, layout: layoutEnabled ? effectiveLayout : null, layoutPreference } }));
    }
    apply();
    document.addEventListener('DOMContentLoaded', apply, { once: true });
    document.addEventListener('change', event => {
        if (event.target.matches('[data-public-theme-select]')) {
            preference = modes.includes(event.target.value) ? event.target.value : 'default';
            persist(key, preference);
        } else if (event.target.matches('[data-public-palette-select]')) {
            palettePreference = permitted(event.target.value) ? event.target.value : 'default';
            persist(paletteKey, palettePreference);
        } else if (event.target.matches('[data-public-layout-select]')) {
            if (!layoutEnabled) return;
            layoutPreference = layouts.includes(event.target.value) ? event.target.value : 'default';
            persist(layoutKey, layoutPreference);
        } else return;
        apply();
    });
    system.addEventListener('change', () => {
        if (preference === 'system' || (preference === 'default' && defaultMode === 'system')) apply();
    });
    window.addEventListener('storage', event => {
        if (![key, paletteKey, layoutKey, null].includes(event.key)) return;
        preference = modes.includes(read(key)) ? read(key) : 'default';
        palettePreference = readPalette();
        layoutPreference = layoutEnabled ? readLayout() : 'default';
        apply();
    });
})();
