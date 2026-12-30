@if(!request()->is('*settings/history') && app(\App\Services\Weather\StationDayRepair::class)->needsAttention())
    <div class="mb-6 p-4 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-xl" role="status">
        <h3 class="text-sm font-semibold text-amber-900 dark:text-amber-200">{{ __('Older day totals can be wrong') }}</h3>
        <p class="mt-1 text-sm text-amber-800 dark:text-amber-300">
            {{ __('Older versions used the day of the server instead of the day at your station. You can check your history and repair it.') }}
        </p>
        <div class="mt-3 flex flex-wrap items-center gap-4">
            <a href="{{ route('admin.settings.group', 'history') }}#day-repair" class="text-sm font-medium text-amber-900 dark:text-amber-200 underline">{{ __('Go to the repair') }}</a>
            <form method="POST" action="{{ route('admin.settings.history.day-repair.dismiss') }}">
                @csrf
                <button type="submit" class="text-sm text-amber-800 dark:text-amber-300 underline">{{ __('Hide this message') }}</button>
            </form>
        </div>
    </div>
@endif
