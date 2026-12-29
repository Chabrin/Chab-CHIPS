<?php

namespace App\Http\Controllers;

use App\Services\ReturnDueService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Return due dates: the figures behind the bar and the dashboard card, and the drill-down page that shows HR managers and
 * Directors who held each return behind. The rules are in ReturnDueService.
 */
class ReturnDueController extends Controller
{
    protected ReturnDueService $due;

    /**
     * Inject the service that works out due dates and who holds each return.
     */
    public function __construct(ReturnDueService $due) {
        $this->due = $due;
    }

    /**
     * The figures for the bar and the card, for the signed-in user's own scope. A failure is logged and answered as "nothing
     * to show", so a problem here can never get in the way of the page the bar sits on.
     */
    public function summary(Request $request): JsonResponse {
        try {
            $summary = $this->due->summary($request->user());
        } catch (\Throwable $e) {
            Log::error('Return due summary failed: ' . $e->getMessage());
            $summary = ['visible' => false, 'error' => true];
        }

        return response()->json($summary)->header('Cache-Control', 'no-store');
    }

    /**
     * The drill-down page for HR managers and Directors: one month day by day, what is unpaid and with whom, and the days of
     * delay credited to each person.
     */
    public function page(Request $request) {
        abort_unless($this->due->viewer($request->user())['granular'], 403);

        $filters = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'day' => ['nullable', 'integer', 'min:1', 'max:31'],
            'stage' => ['nullable', 'string', 'max:60'],
            'zone' => ['nullable', 'integer'],
            'property' => ['nullable', 'string', 'max:60'],
            'person' => ['nullable', 'string', 'max:60'],
        ]);
        $today = Carbon::today();
        $month = Carbon::createFromFormat('Y-m-d', ($filters['month'] ?? $today->format('Y-m')) . '-01')->startOfDay();
        $report = $this->due->monthReport((int) $month->year, (int) $month->month, array_filter($filters, fn ($value, $key) => $key !== 'month' && $key !== 'day' && $value !== null && $value !== '', ARRAY_FILTER_USE_BOTH));
        $day = isset($filters['day']) && (int) $filters['day'] <= $month->daysInMonth ? (int) $filters['day'] : null;

        $listed = array_values(array_filter($report['rows'], fn ($row) => $day ? ($row['due'] && (int) $row['due']->day === $day) : $row['bucket'] === 'overdue'));
        usort($listed, fn ($a, $b) => [$b['overdue_days'], $a['return_code']] <=> [$a['overdue_days'], $b['return_code']]);

        return view('dashboards.returns-due', [
            'report' => $report, 'month' => $month, 'day' => $day, 'filters' => $filters, 'listed' => array_slice($listed, 0, 300), 'listedTotal' => count($listed),
            'previous' => $month->copy()->subMonthNoOverflow()->format('Y-m'), 'next' => $month->copy()->addMonthNoOverflow()->format('Y-m'),
            'stages' => $report['stage_options'],
        ]);
    }
}
