<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Weather\StationDayRepair;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** Settings → History: repair day totals from before station days (#193). */
class StationDayRepairController extends Controller
{
    public function __construct(private readonly StationDayRepair $repair) {}

    /** What the card needs, or null when there is nothing to show. */
    public static function pageData(): ?array
    {
        $repair = app(StationDayRepair::class);
        $state = $repair->state();
        if ($state === null) {
            return null;
        }
        if ($state['status'] === 'done') {
            return ['done' => true, 'result' => $state['result'], 'plan' => null, 'examples' => []];
        }
        if (! $repair->applies()) {
            return null;
        }

        $plan = $repair->plan();
        $examples = array_filter($plan['changes'] ?? [], static fn (array $change): bool => array_key_exists('rain_total', $change['set'] ?? []));

        return ['done' => false, 'result' => null, 'plan' => $plan, 'examples' => array_slice(array_reverse($examples, true), 0, 10, true)];
    }

    /** One step of the check. The page asks again until it is ready. */
    public function check(Request $request): JsonResponse
    {
        try {
            $plan = $this->repair->check($request->boolean('restart'));
        } catch (RuntimeException $e) {
            return response()->json(['message' => __($e->getMessage())], 409);
        }

        return response()->json(['ready' => $plan['phase'] === 'ready', 'progress' => $this->repair->progress($plan)]);
    }

    public function apply(): RedirectResponse
    {
        return $this->answer(fn (): array => $this->repair->apply(), ':days day(s) and :readings reading time(s) repaired.');
    }

    public function undo(): RedirectResponse
    {
        return $this->answer(fn (): array => $this->repair->undo(), ':days day(s) and :readings reading time(s) put back.');
    }

    public function dismiss(): RedirectResponse
    {
        try {
            $this->repair->dismiss();
        } catch (RuntimeException $e) {
            return back()->with('error', __($e->getMessage()));
        }

        return back();
    }

    private function answer(callable $work, string $message): RedirectResponse
    {
        $to = redirect()->route('admin.settings.group', 'history');

        try {
            $result = $work();
        } catch (RuntimeException $e) {
            // Database errors are RuntimeExceptions too, and hold SQL.
            if (get_class($e) !== RuntimeException::class) {
                report($e);

                return $to->with('error', __('That did not work, and nothing was changed. See the application log.'));
            }

            return $to->with('error', __($e->getMessage()));
        }

        $text = __($message, ['days' => $result['days'], 'readings' => $result['readings']]);
        if ($result['skipped'] > 0) {
            $text .= ' '.__(':count day(s) had changed in the meantime and were left alone.', ['count' => $result['skipped']]);
        }

        return $to->with('success', $text);
    }
}
