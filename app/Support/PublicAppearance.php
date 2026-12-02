<?php

namespace App\Support;

use App\Models\Setting;
use Throwable;

final class PublicAppearance
{
    public const PALETTES = ['weathernode' => 'WeatherNode', 'ocean' => 'Ocean', 'forest' => 'Forest', 'solar-flare' => 'Solar Flare'];

    public const MODES = ['dark', 'light', 'system'];

    /** Visitor choices. Dashboard is a per-device kiosk view for a TV or tablet. */
    public const LAYOUTS = ['standard' => 'Standard', 'compact' => 'Compact', 'dashboard' => 'Dashboard'];

    /** Station defaults. Dashboard would hide the header and menus for every visitor, so it is never a default. */
    public const STATION_LAYOUTS = ['standard', 'compact'];

    /** A saved dashboard grid never exceeds the kiosk's own column limit. */
    public const DASHBOARD_MAX_COLS = 12;

    /** Only published custom colours may be offered; saving a draft never exposes it. */
    public static function visitorPalettes(): array
    {
        try {
            $allowed = Setting::getValue('appearance.visitor_palettes', []);
        } catch (Throwable) {
            return [];
        }
        if (! is_array($allowed)) {
            return [];
        }
        $choices = [];
        foreach (self::PALETTES as $id => $label) {
            if (in_array($id, $allowed, true)) {
                $choices[$id] = __($label);
            }
        }
        if (in_array('custom', $allowed, true) && ($custom = CustomTheme::stored(true))) {
            $choices['custom'] = $custom['name'];
        }

        return $choices;
    }

    public static function settings(): array
    {
        try {
            $palette = Setting::getValue('appearance.palette', 'weathernode');
            $mode = Setting::getValue('appearance.color_mode', 'dark');
            $layout = Setting::getValue('appearance.layout', 'standard');
        } catch (Throwable) {
            // Error and first-run pages must work before settings are available.
            $palette = 'weathernode';
            $mode = 'dark';
            $layout = 'standard';
        }
        $mode = in_array($mode, self::MODES, true) ? $mode : 'dark';
        $layout = in_array($layout, self::STATION_LAYOUTS, true) ? $layout : 'standard';

        if ($palette === 'custom' && ($custom = CustomTheme::stored(true))) {
            return ['palette' => $custom['base'], 'mode' => $mode, 'layout' => $layout, 'custom' => $custom];
        }

        return [
            'palette' => is_string($palette) && array_key_exists($palette, self::PALETTES) ? $palette : 'weathernode',
            'mode' => $mode,
            'layout' => $layout,
        ];
    }

    /**
     * The owner's arranged dashboard, or null when nothing usable is stored.
     * Shape: cols, items[id] = {x, y, w, h, auto}, hidden tile ids.
     */
    public static function storedDashboardLayout(): ?array
    {
        try {
            return self::normalizeDashboardLayout(Setting::getValue('appearance.dashboard_layout'));
        } catch (Throwable) {
            return null;
        }
    }

    public static function dashboardPublished(): bool
    {
        try {
            return Setting::getValue('appearance.dashboard_published', false) === true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Missing means visitors may still arrange, which is how the kiosk works today. */
    public static function visitorsMayArrangeDashboard(): bool
    {
        try {
            return Setting::getValue('appearance.dashboard_visitor_arrange', true) === true;
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * What the public dashboard is allowed to see. An unpublished layout stays on the server.
     *
     * @return array{arrange: bool, cols: int|null, items: array<string, array{x: int, y: int, w: int, h: int, auto: bool}>|null, hidden: list<string>}
     */
    public static function dashboardForVisitor(): array
    {
        $layout = self::dashboardPublished() ? self::storedDashboardLayout() : null;

        return [
            'arrange' => self::visitorsMayArrangeDashboard(),
            'cols' => $layout['cols'] ?? null,
            'items' => $layout['items'] ?? null,
            'hidden' => $layout['hidden'] ?? [],
        ];
    }

    /**
     * Keep a dashboard payload only when every tile is a whole-cell rectangle inside the grid.
     * One bad tile rejects the whole payload so a save cannot quietly drop part of the arrangement.
     *
     * @return array{cols: int, items: array<string, array{x: int, y: int, w: int, h: int, auto: bool}>, hidden: list<string>}|null
     */
    public static function normalizeDashboardLayout(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $cols = self::wholeNumber($value['cols'] ?? null);
        $itemsIn = $value['items'] ?? null;
        $hiddenIn = $value['hidden'] ?? [];
        if ($cols === null || $cols < 1 || $cols > self::DASHBOARD_MAX_COLS || ! is_array($itemsIn) || ! is_array($hiddenIn)) {
            return null;
        }
        if ($itemsIn === [] || count($itemsIn) > 40 || count($hiddenIn) > 40) {
            return null;
        }
        $items = [];
        foreach ($itemsIn as $id => $item) {
            if (! is_string($id) || preg_match('/^[a-z0-9_-]+$/', $id) !== 1 || ! is_array($item)) {
                return null;
            }
            $x = self::wholeNumber($item['x'] ?? null);
            $y = self::wholeNumber($item['y'] ?? null);
            $w = self::wholeNumber($item['w'] ?? null);
            $h = self::wholeNumber($item['h'] ?? null);
            $auto = $item['auto'] ?? true;
            if ($x === null || $y === null || $w === null || $h === null || ! is_bool($auto)) {
                return null;
            }
            if ($w < 1 || $h < 1 || $w > $cols || $h > 40 || $x > $cols - $w || $y > 200 || $x < 0 || $y < 0) {
                return null;
            }
            $items[$id] = ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'auto' => $auto];
        }
        $hidden = [];
        foreach ($hiddenIn as $id) {
            if (! is_string($id) || preg_match('/^[a-z0-9_-]+$/', $id) !== 1) {
                return null;
            }
            $hidden[] = $id;
        }

        return ['cols' => $cols, 'items' => $items, 'hidden' => $hidden];
    }

    private static function wholeNumber(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }
}
