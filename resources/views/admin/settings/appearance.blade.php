@extends('layouts.admin')

@section('title', __('Appearance'))

@section('content')
<div class="space-y-6">
    <!-- Header -->
    <div class="flex items-center justify-between">
        <div>
            <h1 class="text-2xl font-bold text-white flex items-center gap-3">
                <svg class="w-8 h-8 text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01"/>
                </svg>
                {{ __('Appearance') }}
            </h1>
            <p class="text-gray-400 mt-1">{{ __('Public colour palette, colour mode, layout and visual effects') }}</p>
        </div>
        <a href="{{ route('admin.settings.index') }}" class="text-gray-400 hover:text-white transition-colors">
            ← {{ __('Back to Settings') }}
        </a>
    </div>

    @if(session('success'))
        <div class="rounded-lg border border-emerald-700/50 bg-emerald-900/30 px-4 py-3 text-emerald-200">
            {{ session('success') }}
            <p class="mt-2 text-sm text-emerald-300/90">{{ __('Open or refresh the public site (home/dashboard) to see the change.') }}</p>
        </div>
    @endif

    <form action="{{ route('admin.settings.appearance.update') }}" method="POST" class="space-y-6">
        @csrf

        <div class="bg-gray-800/50 rounded-xl border border-gray-700 p-6">
            <h2 class="text-lg font-semibold text-white mb-4">{{ __('Visual effects') }}</h2>
            <p class="text-sm text-gray-400 mb-4">{{ __('With Flat, the entire public site uses a simplified design: no glass effects, blur, or animations; data and functionality stay the same.') }}</p>
            <p class="text-xs text-gray-500 mb-4">{{ __('Applies to the public weather pages (dashboard, login, etc.); the admin panel is unchanged.') }}</p>

            <div class="flex flex-wrap gap-4">
                <label class="flex items-center gap-3 p-4 rounded-lg border cursor-pointer transition-colors {{ ($siteTheme ?? 'fx') === 'fx' ? 'border-cyan-500 bg-cyan-900/20' : 'border-gray-600 hover:border-gray-500' }}">
                    <input type="radio" name="appearance_theme" value="fx" {{ ($siteTheme ?? 'fx') === 'fx' ? 'checked' : '' }} class="w-4 h-4 text-cyan-500 focus:ring-cyan-500">
                    <span class="font-medium text-white">{{ __('FX (rich)') }}</span>
                </label>
                <label class="flex items-center gap-3 p-4 rounded-lg border cursor-pointer transition-colors {{ ($siteTheme ?? 'fx') === 'flat' ? 'border-cyan-500 bg-cyan-900/20' : 'border-gray-600 hover:border-gray-500' }}">
                    <input type="radio" name="appearance_theme" value="flat" {{ ($siteTheme ?? 'fx') === 'flat' ? 'checked' : '' }} class="w-4 h-4 text-cyan-500 focus:ring-cyan-500">
                    <span class="font-medium text-white">{{ __('Flat (simplified)') }}</span>
                </label>
            </div>
        </div>

        @if($errors->any())
            <div role="alert" class="rounded-lg border border-red-500 p-4 text-red-300">
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif

        <fieldset class="bg-gray-800/50 rounded-xl border border-gray-700 p-6">
            <legend class="text-lg font-semibold text-white px-2">{{ __('Colour palette') }}</legend>
            <p class="text-sm text-gray-400 mb-4">{{ __('Each palette supports light and dark modes with either FX or Flat.') }}</p>
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                @foreach($palettes as $id => $label)
                    @php
                        $swatch = match ($id) {
                            'ocean' => ['#132830', '#0f766e', '#f0fdfa'],
                            'forest' => ['#1b2a21', '#15803d', '#f0fdf4'],
                            'solar-flare' => ['#2c1838', '#f97316', '#fff1d6'],
                            default => ['#1a2332', '#2563eb', '#f1f5f9'],
                        };
                    @endphp
                    <label class="block rounded-lg border border-gray-600 p-4 cursor-pointer">
                        <span class="flex rounded-md overflow-hidden h-12 mb-3" aria-hidden="true">
                            @foreach($swatch as $colour)<span class="flex-1" style="background: {{ $colour }}"></span>@endforeach
                        </span>
                        <span class="flex items-center gap-2 text-white">
                            <input type="radio" name="appearance_palette" value="{{ $id }}" @checked(old('appearance_palette', isset($publicAppearance['custom']) ? 'custom' : $publicAppearance['palette']) === $id)>
                            {{ __($label) }}
                            @if($id === 'weathernode')<span class="text-xs text-gray-400">{{ __('Original / default') }}</span>@endif
                        </span>
                    </label>
                @endforeach
                @if($customTheme)
                    <label class="block rounded-lg border border-gray-600 p-4 cursor-pointer">
                        <span class="flex items-center gap-2 text-white">
                            <input type="radio" name="appearance_palette" value="custom" @checked(old('appearance_palette', isset($publicAppearance['custom']) ? 'custom' : $publicAppearance['palette']) === 'custom')>
                            {{ $publicAppearance['custom']['name'] ?? $customTheme['name'] }}
                        </span>
                        <span class="text-xs text-gray-400">{{ __('Custom theme') }}</span>
                    </label>
                @endif
            </div>
            <a href="{{ route('admin.settings.theme-creator') }}" class="inline-block mt-4 text-cyan-400 hover:underline">{{ __('Theme creator') }} →</a>
        </fieldset>

        <div class="bg-gray-800/50 rounded-xl border border-gray-700 p-6">
            <label for="appearance-color-mode" class="block text-lg font-semibold text-white mb-2">{{ __('Default colour mode') }}</label>
            <select id="appearance-color-mode" name="appearance_color_mode" class="bg-gray-900 border-gray-600 text-white rounded-lg">
                @foreach(['dark' => __('Dark mode'), 'light' => __('Light mode'), 'system' => __('System')] as $value => $label)
                    <option value="{{ $value }}" @selected(old('appearance_color_mode', $publicAppearance['mode']) === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <p class="text-sm text-gray-400 mt-3">{{ __('Visitors can override this on the public site. System follows their device preference. The admin theme is separate.') }}</p>
        </div>

        <div class="bg-gray-800/50 rounded-xl border border-gray-700 p-6">
            <label for="appearance-layout" class="block text-lg font-semibold text-white mb-2">{{ __('Default layout') }}</label>
            <select id="appearance-layout" name="appearance_layout" class="bg-gray-900 border-gray-600 text-white rounded-lg">
                @foreach(\App\Support\PublicAppearance::STATION_LAYOUTS as $value)
                    <option value="{{ $value }}" @selected(old('appearance_layout', $publicAppearance['layout'] ?? 'standard') === $value)>{{ __(\App\Support\PublicAppearance::LAYOUTS[$value]) }}</option>
                @endforeach
            </select>
            <p class="text-sm text-gray-400 mt-3">{{ __('Compact uses smaller spacing and type on every public page. Visitors can pick Standard, Compact or Dashboard under Menu on the public site.') }}</p>
            <p class="text-sm text-gray-400 mt-2">{{ __('Dashboard is a kiosk view for a TV or tablet. It hides the header, menus and footer and keeps the screen awake, so it is chosen per device and cannot be the station default. Open /?layout=dashboard on that device to start it. iPad Safari has no page fullscreen; use Add to Home Screen there.') }}</p>
        </div>

        <fieldset class="bg-gray-800/50 rounded-xl border border-gray-700 p-6">
            <legend class="text-lg font-semibold text-white px-2">{{ __('Dashboard layout') }}</legend>
            <p class="text-sm text-gray-400 mb-4">{{ __('Arrange the tiles on the public dashboard while you are signed in, then choose Save as station default. Visitors who switch to Dashboard see that layout. Uncheck the box below to stop showing it.') }}</p>
            @if($dashboardLayout)
                <p class="text-sm text-gray-300 mb-4">{{ __('Tiles saved') }}: {{ count($dashboardLayout['items']) }}. {{ __('Columns') }}: {{ $dashboardLayout['cols'] }}.</p>
            @else
                <p class="text-sm text-gray-300 mb-4">{{ __('No station layout saved yet.') }}</p>
            @endif
            <a href="{{ url('/?layout=dashboard') }}" class="inline-block mb-4 text-cyan-400 hover:underline">{{ __('Open the dashboard') }}</a>
            <label class="flex items-center gap-3 text-white mb-3">
                <input type="hidden" name="appearance_dashboard_published" value="0">
                <input type="checkbox" name="appearance_dashboard_published" value="1" @checked(filter_var(old('appearance_dashboard_published', $dashboardPublished), FILTER_VALIDATE_BOOLEAN))>
                {{ __('Show this layout to visitors who switch to Dashboard') }}
            </label>
            <label class="flex items-center gap-3 text-white">
                <input type="hidden" name="appearance_dashboard_visitor_arrange" value="0">
                <input type="checkbox" name="appearance_dashboard_visitor_arrange" value="1" @checked(filter_var(old('appearance_dashboard_visitor_arrange', $dashboardVisitorArrange), FILTER_VALIDATE_BOOLEAN))>
                {{ __('Visitors may rearrange and hide tiles on their own device') }}
            </label>
            <p class="text-sm text-gray-400 mt-3">{{ __('A visitor arrangement stays in that browser and replaces the station layout. With this off, every visitor sees the station layout.') }}</p>
        </fieldset>

        <fieldset class="bg-gray-800/50 rounded-xl border border-gray-700 p-6">
            <legend class="text-lg font-semibold text-white px-2">{{ __('Visitor theme choices') }}</legend>
            <input type="hidden" name="appearance_visitor_palettes_present" value="1">
            <p class="text-sm text-gray-400 mb-4">{{ __('Select themes visitors may choose. Leave all unchecked to use only the station palette.') }}</p>
            @php($selectedVisitorPalettes = old('appearance_visitor_palettes_present') ? old('appearance_visitor_palettes', []) : array_keys($visitorPalettes))
            <div class="grid gap-3 sm:grid-cols-2">
                @foreach($palettes as $id => $label)
                    <label class="flex items-center gap-3 text-white">
                        <input type="checkbox" name="appearance_visitor_palettes[]" value="{{ $id }}" @checked(in_array($id, (array) $selectedVisitorPalettes, true))>
                        {{ __($label) }}
                    </label>
                @endforeach
                @if($publishedCustomTheme)
                    <label class="flex items-center gap-3 text-white">
                        <input type="checkbox" name="appearance_visitor_palettes[]" value="custom" @checked(in_array('custom', (array) $selectedVisitorPalettes, true))>
                        {{ $publishedCustomTheme['name'] }} <span class="text-xs text-gray-400">{{ __('Custom theme') }}</span>
                    </label>
                @endif
            </div>
            <p class="text-sm text-gray-400 mt-4">{{ __('Custom themes use the last applied version. Apply a custom theme once to offer it here; saved drafts stay unpublished.') }}</p>
            <p class="text-sm text-gray-400 mt-2">{{ __('Visitors keep their choice on their device. Removed choices return to the station default on their next page load.') }}</p>
        </fieldset>

        <div class="flex justify-end">
            <button type="submit" class="px-4 py-2 bg-cyan-600 hover:bg-cyan-500 text-white font-medium rounded-lg transition-colors">
                {{ __('Save') }}
            </button>
        </div>
    </form>
</div>
@endsection
