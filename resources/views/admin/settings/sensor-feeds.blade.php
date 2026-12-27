@extends('layouts.admin')

@section('title', __('Additional Sensor Feeds'))

@section('content')
@php
    $input = 'w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white focus:ring-blue-500 dark:focus:ring-blue-400 focus:border-blue-500 dark:focus:border-blue-400';
    $card = 'bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-100 dark:border-gray-700';
    $focusFeed = session('focus_feed');
@endphp

<div class="w-full">
    <nav class="mb-6 text-sm">
        <ol class="flex items-center space-x-2">
            <li><a href="{{ route('admin.settings.index') }}" class="text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">{{ __('Settings') }}</a></li>
            <li><svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg></li>
            <li class="text-gray-900 dark:text-white font-medium">{{ __('Additional Sensor Feeds') }}</li>
        </ol>
    </nav>

    <div class="mb-8 flex items-center space-x-4">
        <div class="p-3 rounded-xl bg-violet-100 dark:bg-violet-900/30">
            <svg class="w-8 h-8 text-violet-600 dark:text-violet-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"/>
            </svg>
        </div>
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Additional Sensor Feeds') }}</h1>
            <p class="text-gray-500 dark:text-gray-400">{{ __('Import sensors from other sources alongside your primary live data source, without overwriting it or creating a second station.') }}</p>
        </div>
    </div>

    @if(session('success'))
        <div class="mb-6 p-4 bg-green-50 dark:bg-green-900/20 border border-green-200 dark:border-green-800 rounded-xl text-green-800 dark:text-green-200">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div class="mb-6 p-4 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 rounded-xl">
            <ul class="list-disc list-inside text-sm text-red-800 dark:text-red-200 space-y-1">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="mb-6 p-4 {{ $card }} text-sm text-gray-600 dark:text-gray-300">
        <p class="font-medium text-gray-900 dark:text-white mb-1">{{ __('How this works') }}</p>
        <p>{{ __('Your primary live source still creates each weather reading. Additional feeds stage their latest values and fill empty slots, free extra channels, or the More Sensors card when the primary reading is saved.') }}</p>
        <p class="mt-2">
            <a href="{{ route('admin.settings.group', 'livedata') }}" class="text-blue-600 dark:text-blue-400 hover:underline font-medium">{{ __('Primary Live Data Source') }}</a>
        </p>
    </div>

    {{-- Add feed --}}
    <div class="mb-8 {{ $card }} p-5">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">{{ __('Add feed') }}</h2>
        <form action="{{ route('admin.settings.sensor-feeds.store') }}" method="POST" class="grid gap-4 md:grid-cols-[1fr,1fr,auto] items-end">
            @csrf
            <div>
                <label class="block text-sm font-medium text-gray-900 dark:text-white mb-1">{{ __('Name') }}</label>
                <input type="text" name="name" value="{{ old('name', 'Greenhouse') }}" class="{{ $input }}" required maxlength="80">
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-900 dark:text-white mb-1">{{ __('Type') }}</label>
                <select name="type" class="{{ $input }}" required>
                    @foreach($types as $value => $label)
                        <option value="{{ $value }}" @selected(old('type') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white font-medium rounded-lg">{{ __('Add') }}</button>
        </form>
    </div>

    @forelse($feeds as $feed)
        @php
            $health = $feed['health'];
            $state = $health['state'] ?? 'waiting';
            $stateLabel = match ($state) {
                'ok' => __('Receiving'),
                'stale' => __('Stale'),
                'error' => __('Error'),
                default => __('Waiting for data'),
            };
            $stateClass = match ($state) {
                'ok' => 'bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-200',
                'stale' => 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-200',
                'error' => 'bg-red-100 text-red-800 dark:bg-red-900/30 dark:text-red-200',
                default => 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200',
            };
            $type = $feed['type'];
            $config = $feed['config'] ?? [];
        @endphp

        <div id="feed-{{ $feed['id'] }}" class="mb-6 {{ $card }} {{ $focusFeed === $feed['id'] ? 'ring-2 ring-blue-500' : '' }}"
             x-data="sensorFeedEditor(@js([
                 'id' => $feed['id'],
                 'mappings' => $feed['mappings'] ?? [],
                 'discoverUrl' => route('admin.settings.sensor-feeds.discover', $feed['id']),
                 'destinations' => $destinations,
                 'channels' => $channels,
                 'csrf' => csrf_token(),
             ]))">
            <form action="{{ route('admin.settings.sensor-feeds.update', $feed['id']) }}" method="POST" class="divide-y divide-gray-100 dark:divide-gray-700">
                @csrf
                <div class="p-5 flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div class="flex items-center gap-3 mb-1">
                            <h3 class="text-lg font-semibold text-gray-900 dark:text-white">{{ $feed['name'] }}</h3>
                            <span class="text-xs px-2 py-0.5 rounded-full {{ $stateClass }}">{{ $stateLabel }}</span>
                        </div>
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ $types[$type] ?? $type }}</p>
                        @if($health['last_received'] ?? null)
                            <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">{{ __('Last received') }}: {{ $health['last_received']->diffForHumans() }}</p>
                        @endif
                        @if(($health['error']['message'] ?? null))
                            <p class="text-xs text-red-600 dark:text-red-400 mt-1">{{ $health['error']['message'] }}</p>
                        @endif
                    </div>
                    <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                        <input type="hidden" name="enabled" value="0">
                        <input type="checkbox" name="enabled" value="1" class="rounded border-gray-300" @checked($feed['enabled'])>
                        {{ __('Enabled') }}
                    </label>
                </div>

                <div class="p-5 grid gap-4 md:grid-cols-2">
                    <div>
                        <label class="block text-sm font-medium text-gray-900 dark:text-white mb-1">{{ __('Name') }}</label>
                        <input type="text" name="name" value="{{ $feed['name'] }}" class="{{ $input }}" required maxlength="80">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-900 dark:text-white mb-1">{{ __('Stale after (minutes)') }}</label>
                        <input type="number" name="stale_minutes" value="{{ $feed['stale_minutes'] }}" min="1" max="240" class="{{ $input }}" required>
                    </div>

                    @if($type === 'json_push')
                        <div class="md:col-span-2">
                            <label class="block text-sm font-medium text-gray-900 dark:text-white mb-1">{{ __('Push URL') }}</label>
                            <code class="block text-xs p-3 rounded-lg bg-gray-100 dark:bg-gray-900 break-all">{{ $feed['push_url'] }}</code>
                            <label class="mt-3 inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                <input type="checkbox" name="regenerate_token" value="1" class="rounded border-gray-300">
                                {{ __('Make a new token when I save') }}
                            </label>
                            <pre class="mt-3 p-3 rounded-lg bg-gray-100 dark:bg-gray-900 text-xs overflow-x-auto">curl -X POST '{{ $feed['push_url'] }}' \
  -H 'Content-Type: application/json' \
  -d '{"units":"metric","outTemp":18.4,"outHumidity":62,"extraTemp1":21.0,"extraHumid1":55}'</pre>
                        </div>
                    @elseif($type === 'json_pull')
                        <div class="md:col-span-2">
                            <label class="block text-sm font-medium text-gray-900 dark:text-white mb-1">{{ __('JSON URL') }}</label>
                            <input type="text" name="config[url]" value="{{ $config['url'] ?? '' }}" class="{{ $input }}" placeholder="http://192.168.1.10/sensors.json">
                        </div>
                    @elseif($type === 'local_file')
                        <div>
                            <label class="block text-sm font-medium text-gray-900 dark:text-white mb-1">{{ __('File format') }}</label>
                            <select name="config[format]" class="{{ $input }}">
                                @foreach($localFileFormats as $format)
                                    <option value="{{ $format }}" @selected(($config['format'] ?? 'weewx') === $format)>{{ $format }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-900 dark:text-white mb-1">{{ __('Fetch mode') }}</label>
                            <select name="config[fetch_mode]" class="{{ $input }}">
                                <option value="file" @selected(($config['fetch_mode'] ?? 'file') === 'file')>{{ __('Local file') }}</option>
                                <option value="local_api" @selected(($config['fetch_mode'] ?? '') === 'local_api')>{{ __('Local API URL') }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-900 dark:text-white mb-1">{{ __('File path') }}</label>
                            <input type="text" name="config[file_path]" value="{{ $config['file_path'] ?? '' }}" class="{{ $input }}" placeholder="/var/tmp/realtime.txt">
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-900 dark:text-white mb-1">{{ __('API URL') }}</label>
                            <input type="text" name="config[api_url]" value="{{ $config['api_url'] ?? '' }}" class="{{ $input }}" placeholder="http://192.168.1.10/realtime.txt">
                        </div>
                    @elseif($type === 'wu_push')
                        <div class="md:col-span-2 space-y-2 text-sm">
                            <p>{{ __('Upload address') }}: <code class="break-all">{{ $feed['push_url'] }}</code></p>
                            <p>{{ __('Station key') }}: <code>{{ $config['station_key'] ?? '' }}</code></p>
                            <p class="text-gray-500 dark:text-gray-400">{{ __('Use any station ID. Put the station key in the PASSWORD field.') }}</p>
                        </div>
                    @elseif($type === 'ecowitt_push')
                        <div class="md:col-span-2 text-sm text-gray-600 dark:text-gray-300">
                            <p>{{ __('Point a second Ecowitt Customized upload at:') }} <code class="break-all">{{ $feed['push_url'] }}</code></p>
                            <p class="mt-1">{{ __('This address holds the key of this feed. The IP and name filters from the Ecowitt settings page still apply.') }}</p>
                        </div>
                    @else
                        <div class="md:col-span-2 text-sm text-gray-600 dark:text-gray-300">
                            <p>{{ __('Uses the credentials already configured for this source. Make sure they are filled in on the source settings page.') }}</p>
                        </div>
                    @endif
                </div>

                <div class="p-5 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h4 class="font-semibold text-gray-900 dark:text-white">{{ __('Sensor mappings') }}</h4>
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Discover which fields the feed sends, then choose where each one goes.') }}</p>
                        </div>
                        <button type="button" @click="discover()" :disabled="busy"
                                class="px-4 py-2 bg-violet-600 hover:bg-violet-700 disabled:opacity-50 text-white text-sm font-medium rounded-lg">
                            <span x-show="!busy">{{ __('Discover sensors') }}</span>
                            <span x-show="busy" x-cloak>{{ __('Discovering…') }}</span>
                        </button>
                    </div>

                    <p x-show="message" x-text="message" class="text-sm" :class="error ? 'text-red-600 dark:text-red-400' : 'text-green-700 dark:text-green-300'"></p>

                    <template x-if="mappings.length === 0">
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No mappings yet. Click Discover sensors after the feed has data.') }}</p>
                    </template>

                    <div class="space-y-3" x-show="mappings.length > 0">
                        <template x-for="(row, index) in mappings" :key="row.source_field + '-' + index">
                            <div class="grid gap-3 md:grid-cols-[auto,1.2fr,1.4fr,1fr,1fr] items-center p-3 rounded-lg bg-gray-50 dark:bg-gray-900/40">
                                <label class="inline-flex items-center gap-2 text-sm">
                                    <input type="checkbox" :name="'mappings['+index+'][enabled]'" value="1" x-model="row.enabled" class="rounded border-gray-300">
                                    <span class="sr-only">{{ __('Enabled') }}</span>
                                </label>
                                <div>
                                    <input type="hidden" :name="'mappings['+index+'][source_field]'" :value="row.source_field">
                                    <input type="hidden" :name="'mappings['+index+'][kind]'" :value="row.kind">
                                    <input type="hidden" :name="'mappings['+index+'][unit]'" :value="row.unit">
                                    <div class="text-sm font-mono text-gray-900 dark:text-white" x-text="row.source_field"></div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400" x-text="formatValue(row)"></div>
                                    <div class="text-xs text-amber-700 dark:text-amber-300" x-show="row.primary_occupied">{{ __('Primary already reports this') }}</div>
                                </div>
                                <div>
                                    <select :name="'mappings['+index+'][destination]'" x-model="row.destination" class="{{ $input }} text-sm" @change="onDestinationChange(row)">
                                        <template x-for="(label, value) in destinations" :key="value">
                                            <option :value="value" x-text="label" :selected="row.destination === value"></option>
                                        </template>
                                    </select>
                                </div>
                                <div>
                                    <select :name="'mappings['+index+'][target]'" x-model="row.target" class="{{ $input }} text-sm" x-show="row.destination !== 'more_sensors'" :disabled="row.destination === 'more_sensors'">
                                        <template x-for="opt in targetOptions(row)" :key="opt.value">
                                            <option :value="opt.value" :selected="row.target === opt.value" x-text="opt.label"></option>
                                        </template>
                                    </select>
                                </div>
                                <div>
                                    <input type="text" :name="'mappings['+index+'][label]'" x-model="row.label" class="{{ $input }} text-sm" placeholder="{{ __('Label') }}">
                                </div>
                            </div>
                        </template>
                    </div>
                </div>

                <div class="p-5 flex flex-wrap items-center justify-between gap-3">
                    <button type="submit" class="px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white font-medium rounded-lg">{{ __('Save feed') }}</button>
                </div>
            </form>

            <form action="{{ route('admin.settings.sensor-feeds.destroy', $feed['id']) }}" method="POST" class="px-5 pb-5" data-confirm="{{ __('Remove this additional feed?') }}" onsubmit="return confirm(this.dataset.confirm)">
                @csrf
                @method('DELETE')
                <button type="submit" class="text-sm text-red-600 dark:text-red-400 hover:underline">{{ __('Remove feed') }}</button>
            </form>
        </div>
    @empty
        <div class="{{ $card }} p-8 text-center text-gray-500 dark:text-gray-400">
            {{ __('No additional feeds yet. Add one above to import sensors from another source.') }}
        </div>
    @endforelse
</div>

@push('scripts')
<script>
function sensorFeedEditor(config) {
    return {
        mappings: Array.isArray(config.mappings) ? config.mappings.map(m => ({
            enabled: m.enabled !== false,
            source_field: m.source_field,
            destination: m.destination || 'more_sensors',
            target: m.target || '',
            label: m.label || '',
            kind: m.kind || 'number',
            unit: m.unit || '',
            value: null,
            primary_occupied: false,
        })) : [],
        destinations: config.destinations || {},
        channels: config.channels || {},
        discoverUrl: config.discoverUrl,
        csrf: config.csrf,
        busy: false,
        message: '',
        error: false,

        formatValue(row) {
            if (row.value === null || row.value === undefined) return '';
            if (row.kind === 'temp') return row.value + ' °C';
            if (row.kind === 'humidity') return row.value + '%';
            if (row.kind === 'pressure') return row.value + ' hPa';
            if (row.unit) return row.value + ' ' + row.unit;
            return String(row.value);
        },

        occupiedLabel: @json(__('occupied')),
        discoveryFailedLabel: @json(__('Discovery failed')),

        targetOptions(row) {
            if (row.destination === 'primary_fill') {
                return Object.entries(@json($occupancy)).map(([value, meta]) => ({
                    value,
                    free: meta.available,
                    label: meta.label + (meta.available ? '' : ' (' + this.occupiedLabel + ')'),
                }));
            }
            if (row.destination === 'channel') {
                const options = [];
                Object.entries(this.channels).forEach(([family, meta]) => {
                    for (let i = 1; i <= meta.max; i++) {
                        const value = meta.prefix + i;
                        const free = (meta.free || []).includes(i);
                        options.push({ value, free, label: meta.label + ' #' + i + (free ? '' : ' (' + this.occupiedLabel + ')') });
                    }
                });
                return options;
            }
            return [];
        },

        onDestinationChange(row) {
            const opts = this.targetOptions(row);
            if (row.destination === 'more_sensors') {
                row.target = '';
                return;
            }
            if (!opts.find(o => o.value === row.target)) {
                const used = this.mappings.filter(m => m !== row && m.destination === row.destination).map(m => m.target);
                const open = opts.filter(o => !used.includes(o.value));
                row.target = (open.find(o => o.free) || open[0] || opts[0])?.value || '';
            }
        },

        async discover() {
            this.busy = true;
            this.message = '';
            this.error = false;
            try {
                const response = await fetch(this.discoverUrl, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': this.csrf,
                    },
                });
                const data = await response.json();
                if (!data.success) {
                    this.error = true;
                    this.message = data.message || this.discoveryFailedLabel;
                    return;
                }
                this.mappings = (data.fields || []).map(row => ({
                    enabled: row.enabled !== false,
                    source_field: row.source_field,
                    destination: row.destination,
                    target: row.target || '',
                    label: row.label || '',
                    kind: row.kind || 'number',
                    unit: row.unit || '',
                    value: row.value,
                    primary_occupied: !!row.primary_occupied,
                }));
                this.message = @json(__('Sensors discovered. Review the mappings and save.'));
            } catch (e) {
                this.error = true;
                this.message = e.message || this.discoveryFailedLabel;
            } finally {
                this.busy = false;
            }
        },
    };
}
</script>
@endpush
@endsection
