@props(['labelled' => false, 'layout' => true])
@php($visitorPalettes = \App\Support\PublicAppearance::visitorPalettes())
@if($visitorPalettes)
<label class="public-theme-control">
    <span class="{{ $labelled ? 'text-sm font-medium text-ui-secondary' : 'sr-only' }}">{{ __('Colour palette') }}</span>
    <select data-public-palette-select aria-label="{{ __('Colour palette') }}" title="{{ __('Colour palette') }}">
        <option value="default">{{ __('Station default') }}</option>
        @foreach($visitorPalettes as $id => $label)<option value="{{ $id }}">{{ $label }}</option>@endforeach
    </select>
</label>
@endif
<label class="public-theme-control">
    <span class="{{ $labelled ? 'text-sm font-medium text-ui-secondary' : 'sr-only' }}">{{ __('Colour mode') }}</span>
    <select data-public-theme-select aria-label="{{ __('Colour mode') }}">
        <option value="default">{{ __('Station default') }}</option>
        <option value="light">{{ __('Light mode') }}</option>
        <option value="dark">{{ __('Dark mode') }}</option>
        <option value="system">{{ __('System') }}</option>
    </select>
</label>
@if($layout)
<label class="public-theme-control">
    <span class="{{ $labelled ? 'text-sm font-medium text-ui-secondary' : 'sr-only' }}">{{ __('Layout') }}</span>
    <select data-public-layout-select aria-label="{{ __('Layout') }}">
        <option value="default">{{ __('Station default') }}</option>
        @foreach(\App\Support\PublicAppearance::LAYOUTS as $id => $label)<option value="{{ $id }}">{{ __($label) }}</option>@endforeach
    </select>
</label>
@endif
