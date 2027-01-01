<?php

if (! function_exists('localeUrl')) {
    /**
     * Build the current page URL with an explicit locale prefix.
     * Always generates /xx-xx/path so the switcher works correctly regardless
     * of which locale is the site default. The middleware reads the locale
     * from the route parameter (higher priority than cookie).
     *
     * Used by the language switcher. For hreflang/canonical use localeCanonicalUrl().
     */
    function localeUrl(string $locale): string
    {
        $locales = array_keys(config('localization.locales', []));

        $path     = trim(request()->path(), '/');
        $segments = explode('/', $path);
        if (in_array($segments[0] ?? '', $locales)) {
            array_shift($segments);
        }
        $cleanPath = implode('/', $segments);

        $query = request()->except(['lang', 'locale']);
        $qs    = $query ? '?' . http_build_query($query) : '';

        return url('/' . $locale . '/' . $cleanPath) . $qs;
    }
}

if (! function_exists('localeCanonicalUrl')) {
    /**
     * Build the canonical URL for a locale.
     * The default locale gets no prefix (for hreflang/x-default/sitemap use).
     */
    function localeCanonicalUrl(string $locale): string
    {
        $defaultLocale = app('view')->shared('defaultLocale', config('app.locale', 'en-us'));
        $locales       = array_keys(config('localization.locales', []));

        $path     = trim(request()->path(), '/');
        $segments = explode('/', $path);
        if (in_array($segments[0] ?? '', $locales)) {
            array_shift($segments);
        }
        $cleanPath = implode('/', $segments);

        // Drop display-only params (lang/locale/units) so a single canonical/hreflang
        // target serves all unit variants instead of fragmenting the index.
        $query = request()->except(['lang', 'locale', 'units']);
        $qs    = $query ? '?' . http_build_query($query) : '';

        if ($locale === $defaultLocale) {
            return url('/' . $cleanPath) . $qs;
        }

        return url('/' . $locale . '/' . $cleanPath) . $qs;
    }
}

if (! function_exists('onPublicPage')) {
    /**
     * Whether the current page is one of the given public routes, with or
     * without a locale in the URL (/forecast and /de-de/forecast).
     */
    function onPublicPage(string ...$names): bool
    {
        return request()->routeIs(...$names, ...array_map(static fn (string $name): string => 'locale.' . $name, $names));
    }
}

if (! function_exists('dockerAdminSetupPending')) {
    /**
     * First-run setup is available only for a brand-new install.
     */
    function dockerAdminSetupPending(): bool
    {
        try {
            return ! \App\Models\User::query()->exists();
        } catch (\Throwable $e) {
            // If the users table is not ready yet, hide the setup link/page.
            return false;
        }
    }
}
