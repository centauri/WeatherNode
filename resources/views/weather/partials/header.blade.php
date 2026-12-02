{{-- Shared public header: one stable toolbar, with preferences in a native modal drawer. --}}
<header id="site-header" class="glass border-b border-ui-line/10 sticky top-0 z-50 floating-header"
        google-side-rail-overlap="false" x-data="{ menuOpen: false }">
    <div class="public-header-grid max-w-7xl mx-auto px-4 py-3">
        <a href="{{ route('home') }}" class="public-header-brand flex items-center gap-3 min-w-0">
            <div class="w-8 h-8 shrink-0 bg-gradient-to-br from-ui-accent to-ui-accent-end rounded-lg flex items-center justify-center shadow-lg shadow-ui-accent/30" aria-hidden="true">
                <svg class="w-5 h-5 text-on-accent" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 15a4 4 0 004 4h9a5 5 0 10-.1-9.999 5.002 5.002 0 10-9.78 2.096A4.001 4.001 0 003 15z"/></svg>
            </div>
            <div class="min-w-0">
                <h1 class="public-header-title text-lg font-bold" title="{{ \App\Models\Setting::stationName() }}" @if($dashboardHeader) x-text="station.name" @endif>{{ \App\Models\Setting::stationName() }}</h1>
                <p class="text-xs text-ui-muted truncate" title="{{ \App\Models\Setting::stationLocation() }}">{{ \App\Models\Setting::stationLocation() }}</p>
            </div>
        </a>
        <div class="public-header-clock text-xs sm:text-sm text-ui-secondary">
            <span class="live-indicator inline-block w-2 h-2 shrink-0 bg-green-500 rounded-full" aria-hidden="true"></span>
            <span class="font-display tabular-nums whitespace-nowrap" @if($dashboardHeader) x-text="currentTime" @else id="currentTime" @endif>--:--:--</span>
            <span class="text-ui-subtle" aria-hidden="true">|</span>
            <span class="whitespace-nowrap" @if($dashboardHeader) x-text="currentDate" @else id="currentDate" @endif>{{ $ssrDateLabel ?? '--' }}</span>
            <span class="text-ui-subtle text-xs whitespace-nowrap" @if($dashboardHeader) x-show="currentTimeZoneLabel" x-text="'( ' + currentTimeZoneLabel + ' )'" @else id="currentTimeZoneLabel" @endif></span>
        </div>
        <div class="public-header-actions flex items-center gap-2">
            @if($dashboardHeader && auth()->user()?->is_admin)
                <button type="button" x-cloak x-show="editMode" @click="toggleEditMode()" class="px-3 py-2 rounded-lg bg-ui-accent-strong text-on-accent text-sm">{{ __('Done') }}</button>
            @endif
            <button type="button" x-ref="menuButton" data-public-menu-button
                    @click="$refs.settings.showModal(); menuOpen = true"
                    :aria-expanded="menuOpen" aria-expanded="false" aria-controls="public-settings" aria-haspopup="dialog"
                    class="inline-flex items-center justify-center gap-2 px-3 py-2 rounded-lg border border-ui-line/20 bg-ui-overlay/5 hover:bg-ui-overlay/10 text-sm font-medium min-h-11">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>
                <span>{{ __('Menu') }}</span>
            </button>
        </div>
    </div>
    @if($dashboardHeader)
        {{-- Dashboard (kiosk) layout: the header row is hidden, these float top-right and fade when idle. --}}
        <div class="public-kiosk-controls" data-public-kiosk-controls x-cloak x-show="kioskControlsVisible">
            <button type="button" data-public-fullscreen-button x-show="kioskFullscreenSupported" @click="toggleKioskFullscreen()"
                    :aria-pressed="kioskIsFullscreen" aria-label="{{ __('Fullscreen') }}" title="{{ __('Fullscreen') }}">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8V4h4M20 8V4h-4M4 16v4h4M20 16v4h-4"/></svg>
            </button>
            <button type="button" data-public-kiosk-menu @click="$refs.settings.showModal(); menuOpen = true"
                    aria-controls="public-settings" aria-haspopup="dialog" aria-label="{{ __('Menu') }}" title="{{ __('Menu') }}">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>
            </button>
        </div>
    @endif
    <dialog id="public-settings" x-ref="settings" class="public-settings-dialog" aria-labelledby="public-settings-title"
            @keydown.tab="
                const items = [...$el.querySelectorAll('button:not([disabled]), select:not([disabled]), input:not([disabled]), a[href]')].filter(item => item.getClientRects().length);
                const first = items[0], last = items[items.length - 1];
                if ($event.shiftKey && document.activeElement === first) { $event.preventDefault(); last.focus(); }
                else if (!$event.shiftKey && document.activeElement === last) { $event.preventDefault(); first.focus(); }
            "
            @close="menuOpen = false; $refs.menuButton.focus()"
            @click="if ($event.target === $refs.settings) { const r = $refs.settings.getBoundingClientRect(); if ($event.clientX < r.left || $event.clientX > r.right || $event.clientY < r.top || $event.clientY > r.bottom) $refs.settings.close(); }">
        <div class="flex items-center justify-between gap-3 pb-5 border-b border-ui-line/10">
            <h2 id="public-settings-title" class="text-xl font-bold">{{ __('Settings') }}</h2>
            <button type="button" autofocus @click="$refs.settings.close()" aria-label="{{ __('Close') }}" class="inline-flex items-center justify-center w-11 h-11 rounded-lg hover:bg-ui-overlay/10">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-width="2" d="m6 6 12 12M6 18 18 6"/></svg>
            </button>
        </div>
        <div class="space-y-5 py-5">
            <x-public-theme-select :labelled="true" />
            @if(($siteTheme ?? 'fx') !== 'flat')
                <label class="flex items-center justify-between gap-3 text-sm font-medium text-ui-secondary">
                    <span>{{ __('Visual effects') }}</span>
                    <input type="checkbox" :checked="backgroundEffectsEnabled" @change="toggleBackgroundEffects()" class="w-5 h-5 rounded border-ui-border text-ui-accent-strong" data-public-fx-toggle>
                </label>
            @endif
            <label class="block text-sm font-medium text-ui-secondary">
                <span class="block mb-1.5">{{ __('Language') }}</span>
                <select data-public-language aria-label="{{ __('Language') }}" @change="window.location.assign($event.target.value)">
                    @foreach($localeOptions as $code => $meta)
                        <option value="{{ $dashboardHeader ? request()->fullUrlWithQuery(['lang' => $code]) : localeUrl($code) }}" @selected($activeLocale === $code)>{{ $meta['label'] }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block text-sm font-medium text-ui-secondary">
                <span class="block mb-1.5">{{ __('Units') }}</span>
                <select data-public-units aria-label="{{ __('Units') }}" @change="window.location.assign($event.target.value)">
                    @foreach($unitOptions as $code => $meta)
                        <option value="{{ request()->fullUrlWithQuery(['units' => $code]) }}" @selected($activeUnits === $code)>{{ $meta['label'] }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        @if($dashboardHeader)
            {{-- Dashboard (kiosk) layout: this browser's tiles. A saved arrangement replaces the station layout. --}}
            <fieldset x-cloak x-show="isDashboardLayout && (kioskVisitorArrange || kioskAdmin)" class="border-t border-ui-line/10 pt-5" data-public-kiosk-tiles>
                <legend class="sr-only">{{ __('Dashboard tiles') }}</legend>
                <div class="flex items-center justify-between gap-3 mb-2">
                    <span class="text-sm font-medium text-ui-secondary">{{ __('Dashboard tiles') }}</span>
                    <button type="button" x-show="kioskHidden.length" @click="resetKioskTiles()" class="text-xs text-ui-link hover:underline">{{ __('Show all') }}</button>
                </div>
                <label class="flex items-center justify-between gap-3 text-sm font-medium text-ui-secondary mb-2">
                    <span>{{ __('Arrange tiles') }}</span>
                    <input type="checkbox" :checked="kioskArrange" @change="toggleKioskArrange(); $refs.settings.close()" class="w-5 h-5 rounded border-ui-border text-ui-accent-strong" data-public-kiosk-arrange>
                </label>
                <p class="text-xs text-ui-muted mb-2">{{ __('Drag a tile anywhere; other tiles move out of the way. Drag the corner handle to resize it.') }}</p>
                <button type="button" x-show="kioskArranged" @click="resetKioskGrid()" class="text-xs text-ui-link hover:underline mb-3">{{ __('Reset arrangement') }}</button>
                <p class="text-xs text-ui-muted mb-3" x-show="kioskVisitorArrange">{{ __('Tiles you untick are hidden on this device only. Fewer tiles means bigger tiles.') }}</p>
                <p class="text-xs text-ui-muted mb-3" x-cloak x-show="!kioskVisitorArrange">{{ __('Visitors cannot rearrange. Change the tiles here, then choose Save as station default.') }}</p>
                <div class="space-y-1 max-h-72 overflow-y-auto pr-1">
                    <template x-for="tile in kioskTiles" :key="tile.id">
                        <label class="flex items-center gap-3 py-1.5 text-sm text-ui-secondary">
                            <input type="checkbox" :checked="isKioskTileShown(tile.id)" @change="toggleKioskTile(tile.id)" class="w-5 h-5 rounded border-ui-border text-ui-accent-strong">
                            <span x-text="tile.label"></span>
                        </label>
                    </template>
                </div>
            </fieldset>
        @endif
        @if(auth()->user()?->is_admin)
            <div class="border-t border-ui-line/10 pt-5 space-y-3">
                @if($dashboardHeader)
                    <button type="button" @click="toggleEditMode(); $refs.settings.close()" class="block w-full text-left px-4 py-3 rounded-lg bg-ui-overlay/5 hover:bg-ui-overlay/10" data-public-edit-button>
                        <span x-show="!(isDashboardLayout ? kioskArrange : editMode)">{{ __('Edit') }}</span><span x-cloak x-show="isDashboardLayout ? kioskArrange : editMode">{{ __('Done') }}</span>
                    </button>
                    <button type="button" x-cloak x-show="isDashboardLayout" @click="saveKioskStationLayout()"
                            data-kiosk-station-save data-kiosk-station-save-url="{{ route('admin.settings.dashboard-layout.update') }}"
                            :disabled="kioskStationSave === 'saving'"
                            class="block w-full text-left px-4 py-3 rounded-lg bg-ui-overlay/5 hover:bg-ui-overlay/10 disabled:opacity-60">
                        {{ __('Save as station default') }}
                    </button>
                    <p x-cloak x-show="kioskStationSave === 'saved'" class="text-xs text-ui-muted px-4">{{ __('Saved. Visitors who switch to Dashboard see this layout.') }}</p>
                    <p x-cloak x-show="kioskStationSave === 'error'" class="text-xs text-ui-muted px-4">{{ __('The layout could not be saved.') }}</p>
                @endif
                <a href="{{ route('admin.dashboard') }}" class="block px-4 py-3 rounded-lg bg-ui-accent-strong text-on-accent hover:bg-ui-action">{{ __('Admin') }}</a>
            </div>
        @endif
    </dialog>
</header>
