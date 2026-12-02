# User Guide (WeatherNode)

This guide is for **visitors** using the dashboard.

Admin documentation: see `ADMIN_GUIDE.md`.

## Dashboard basics

- **Auto refresh**: The dashboard fetches updated data periodically. Cards update only when data changes.
- **Per-card timestamps**: Each card shows the actual source timestamp (not just page refresh time).
- **Offline indicators**: When a data source goes stale, the related card shows an **OFFLINE** badge.

## What you can do

- View current conditions, forecasts, and optional sensor widgets.
- If the site is configured with radar/satellite/astronomy pages, you can open them from the UI.

## Appearance

Open **Menu** in the public header, then use **Colour mode** to choose **Light**, **Dark**, or **System** (follow your device). **Station default** removes your override and follows the owner's setting. Your choice is remembered in this browser for this station; it does not change the admin panel. If browser storage is unavailable, the selector still works for the current page.

The station owner chooses the default colour palette and FX/Flat presentation. If the owner enables visitor theme choices, the menu’s **Colour palette** selector offers those themes plus **Station default**. Your palette and colour-mode choices are remembered independently. If the owner removes your selected theme, the next page load returns to the station default. Colour mode and palette do not change weather data or warning categories.

**Layout** in the same menu offers **Standard**, **Compact** (smaller spacing and type on every page) and **Dashboard**. Dashboard turns the home page into a full-screen tile view for a TV or tablet: no header, menus or footer (the advertisement tile stays), the tiles are packed and scaled to fill the screen, and the screen stays awake. When there are too many tiles to stay readable, as on a phone, the view scrolls. You can also open `/?layout=dashboard` to start it. A floating **Menu** button in the corner lets you switch back to Standard. The same menu has **Dashboard tiles**, where you untick the tiles this screen should not show; fewer tiles means bigger tiles. The choice is kept on this device only, and **Show all** brings everything back. Turn on **Arrange tiles** to drag tiles anywhere and resize them by their corner handle; other tiles move out of the way. While arranging the view shows at normal size and scrolls; turn it off to see the fitted result. **Reset arrangement** restores the automatic layout. On other pages a Dashboard choice shows the normal layout.

The same menu contains visual effects, language and units. Close it with the close button, Escape, or a click outside the panel. On phones, the clock stays below the station name; on wider screens it shares the header row.
