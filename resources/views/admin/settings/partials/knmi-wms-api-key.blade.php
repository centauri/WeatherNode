@php
    $hasKnmiWmsKey = \App\Services\OpenData\KnmiWmsConfig::hasApiKey();
    $fieldId = $inputId ?? 'knmi_wms_api_key';
@endphp
<div class="pt-4 border-t border-gray-200 dark:border-gray-700">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
        <label for="{{ $fieldId }}" class="block text-sm font-medium text-gray-900 dark:text-white">
            {{ __('KNMI Data Platform WMS API Key (optional)') }}
        </label>
        @if($hasKnmiWmsKey)
            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300">
                {{ __('Configured · dedicated quota') }}
            </span>
        @else
            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300">
                {{ __('Anonymous · shared quota') }}
            </span>
        @endif
    </div>

    <input type="password"
           name="knmi_wms_api_key"
           id="{{ $fieldId }}"
           value=""
           autocomplete="new-password"
           placeholder="{{ $hasKnmiWmsKey ? __('(configured — leave blank to keep current key)') : __('Leave blank for anonymous access, or paste your free KNMI WMS API key') }}"
           class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white focus:ring-blue-500 dark:focus:ring-blue-400 focus:border-blue-500 dark:focus:border-blue-400">

    <p class="text-xs text-gray-500 dark:text-gray-400 mt-1.5">
        {{ __('Free from KNMI Data Platform (20 req/s & 1,000 req/hr dedicated vs. shared anonymous quota).') }}
        <a href="https://developer.dataplatform.knmi.nl/register"
           target="_blank"
           rel="noopener noreferrer"
           class="text-blue-600 dark:text-blue-400 hover:underline font-medium">{{ __('Create a free account') }}</a>{{ __(', then request a') }}
        <a href="https://developer.dataplatform.knmi.nl/apis"
           target="_blank"
           rel="noopener noreferrer"
           class="text-blue-600 dark:text-blue-400 hover:underline font-medium">{{ __('Web Map Service (WMS) API key') }}</a>
        {{ __('(not Open Data API). Stored encrypted, proxied server-side, and shared by both KNMI Radar Nowcast and KNMI WMS Satellite layers.') }}
    </p>

    @if($hasKnmiWmsKey)
        <label class="mt-2 inline-flex items-center gap-2 text-xs text-gray-600 dark:text-gray-400 cursor-pointer">
            <input type="checkbox"
                   name="knmi_wms_api_key_clear"
                   value="1"
                   class="rounded border-gray-300 dark:border-gray-600 text-red-600 focus:ring-red-500">
            <span>{{ __('Clear saved API key and revert to anonymous access') }}</span>
        </label>
    @endif
</div>
