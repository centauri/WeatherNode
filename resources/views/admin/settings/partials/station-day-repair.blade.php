@php
    $plan = $dayRepair['plan'];
    $changes = $plan ? count($plan['changes']) : 0;
    $hasWork = $plan && ($changes > 0 || $plan['moved'] > 0);
@endphp
<div id="day-repair" class="mt-8 p-6 bg-gray-50 dark:bg-gray-800/50 rounded-xl">
    <h3 class="font-medium text-gray-900 dark:text-white">{{ __('Repair old day totals') }}</h3>

    @if($dayRepair['done'])
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
            {{ __(':days day(s) and :readings reading time(s) repaired.', ['days' => $dayRepair['result']['days'] ?? 0, 'readings' => $dayRepair['result']['readings'] ?? 0]) }}
            {{ __('The old values are kept, so you can go back.') }}
        </p>
        <form method="POST" action="{{ route('admin.settings.history.day-repair.undo') }}" class="mt-4"
              data-confirm="{{ __('Put back the values from before the repair?') }}" onsubmit="return confirm(this.dataset.confirm)">
            @csrf
            <button type="submit" class="px-4 py-2 bg-white dark:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded-lg text-gray-700 dark:text-gray-200 font-medium transition">{{ __('Undo repair') }}</button>
        </form>
    @else
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
            {{ __('Older versions used the day of the server instead of the day at your station. Totals from that time can be wrong. For example, rain can be counted again on the next dry day.') }}
        </p>
        <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
            {{ __('First check that this is the timezone of your station: :timezone.', ['timezone' => \App\Support\StationDay::timezone()]) }}
            {{ __('The check only looks and changes nothing. After that you decide.') }}
        </p>

        @if($plan)
            <div class="mt-4 p-4 bg-white dark:bg-gray-700 rounded-lg text-sm text-gray-700 dark:text-gray-200">
                @if($hasWork)
                    <ul class="list-disc pl-5 space-y-1">
                        <li>{{ __('Days to repair: :count of :total', ['count' => $changes, 'total' => $plan['days_checked']]) }}</li>
                        <li>{{ __('Days with another rain total: :count', ['count' => $plan['rain_changed']]) }}</li>
                        @if($plan['moved'] > 0)
                            <li>{{ __('Readings with a wrong time: :count', ['count' => $plan['moved']]) }}</li>
                        @endif
                        <li>{{ __('Days that do not match your own readings, such as imported days, and stay as they are: :count', ['count' => $plan['days_kept']]) }}</li>
                    </ul>
                    @if($dayRepair['examples'])
                        <table class="mt-4 text-left">
                            <caption class="text-left text-xs text-gray-500 dark:text-gray-400 mb-1">{{ __('Latest days with another rain total') }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col" class="pr-6 py-1 font-medium">{{ __('Date') }}</th>
                                    <th scope="col" class="pr-6 py-1 font-medium">{{ __('Rain now') }}</th>
                                    <th scope="col" class="py-1 font-medium">{{ __('Rain after repair') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($dayRepair['examples'] as $date => $change)
                                    <tr>
                                        <td class="pr-6 py-1">{{ $date }}</td>
                                        <td class="pr-6 py-1">{{ $change['old']['rain_total'] !== null ? $unit->rain((float) $change['old']['rain_total'], $activeUnits ?? 'metric') : '-' }}</td>
                                        <td class="py-1">{{ $change['set']['rain_total'] !== null ? $unit->rain((float) $change['set']['rain_total'], $activeUnits ?? 'metric') : '-' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                @else
                    <p>{{ __('Nothing to repair. Your day totals are fine.') }}</p>
                @endif
            </div>
        @endif

        <div class="mt-4 flex flex-wrap items-center gap-3">
            <button type="button" id="day-repair-check"
                    data-url="{{ route('admin.settings.history.day-repair.check') }}"
                    data-busy="{{ __('Checking…') }}"
                    data-failed="{{ __('The check stopped. Try again.') }}"
                    class="px-4 py-2 {{ $hasWork ? 'bg-white dark:bg-gray-700 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200' : 'bg-blue-600 hover:bg-blue-700 dark:bg-blue-500 dark:hover:bg-blue-600 text-white' }} font-medium rounded-lg transition disabled:opacity-60">
                {{ $plan ? __('Check again') : __('Check my history') }}
            </button>
            @if($hasWork)
                <form method="POST" action="{{ route('admin.settings.history.day-repair.apply') }}"
                      data-confirm="{{ __('Repair your history now? This can take a few minutes. The old values are kept, so you can undo this.') }}" onsubmit="return confirm(this.dataset.confirm)">
                    @csrf
                    <button type="submit" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 dark:bg-blue-500 dark:hover:bg-blue-600 text-white font-medium rounded-lg transition">{{ __('Repair history') }}</button>
                </form>
            @endif
            <p id="day-repair-status" role="status" class="text-sm text-gray-600 dark:text-gray-300"></p>
        </div>
    @endif
</div>

@push('scripts')
<script>
document.getElementById('day-repair-check')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    const status = document.getElementById('day-repair-status');
    button.disabled = true;
    status.textContent = button.dataset.busy;
    try {
        for (let restart = true; ; restart = false) {
            const response = await fetch(button.dataset.url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                body: JSON.stringify({ restart }),
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(response.status === 409 ? data.message : '');
            if (data.ready) break;
            status.textContent = button.dataset.busy + ' ' + data.progress + '%';
        }
        window.location.reload();
    } catch (error) {
        status.textContent = error.message || button.dataset.failed;
        button.disabled = false;
    }
});
</script>
@endpush
