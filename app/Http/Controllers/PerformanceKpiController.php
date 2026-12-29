<?php

namespace App\Http\Controllers;

use App\Models\PerformanceKpi;
use App\Models\PerformanceReviewItem;
use App\Models\Position;
use App\Models\Staff;
use App\Services\Performance\PerformanceAccess;
use App\Services\Performance\PerformanceMeasures;
use App\Services\Performance\PerformanceWeights;
use Database\Seeders\PerformanceStarterKpisSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * HR > Performance Review > KPIs: the criteria each position is rated on, and what each one is worth (its weight). HR adds,
 * edits, switches off and deletes them. A criterion that a review was made from can only be switched off, because the
 * review keeps its own copy and HR should still be able to see what was rated. Only HR can open this.
 */
class PerformanceKpiController extends Controller
{
    private function allow(): void
    {
        abort_unless(Auth::check() && app(PerformanceAccess::class)->isHr(Auth::user()), 403, 'Only HR can set up the review criteria.');
    }

    public function index()
    {
        $this->allow();

        return view('hr.performance.kpis');
    }

    /** The positions HR can set criteria for, each with who it reports to and how many criteria it has. */
    public function positions(): JsonResponse
    {
        $this->allow();

        $staffCounts = Staff::where('current_status_id', 1)->selectRaw('position_id, count(*) as total')->groupBy('position_id')->pluck('total', 'position_id');
        $kpis = PerformanceKpi::active()->selectRaw('position_id, count(*) as total, sum(weight) as weight_total')->groupBy('position_id')->get()->keyBy('position_id');
        $starters = PerformanceKpi::starter()->where('is_active', false)->selectRaw('position_id, count(*) as total')->groupBy('position_id')->pluck('total', 'position_id');
        $all = Position::orderBy('position_name')->get();
        $names = $all->pluck('position_name', 'id');

        return response()->json([
            'success' => true,
            'positions' => $all->where('is_active', true)->map(fn (Position $position) => [
                'id' => $position->id,
                'name' => $position->position_name,
                'reports_to' => $position->reports_to_id ? ($names[$position->reports_to_id] ?? null) : null,
                'staff_count' => (int) ($staffCounts[$position->id] ?? 0),
                'kpi_count' => (int) ($kpis[$position->id]->total ?? 0),
                'weight_total' => round((float) ($kpis[$position->id]->weight_total ?? 0), 2),
                'starter_off' => (int) ($starters[$position->id] ?? 0),
            ])->values(),
        ]);
    }

    public function list(Request $request): JsonResponse
    {
        $this->allow();

        $positionId = (int) $request->query('position_id');
        $position = Position::find($positionId);
        if (! $position) {
            return response()->json(['success' => false, 'error' => 'Choose a position.'], 422);
        }

        return response()->json([
            'success' => true,
            'position' => [
                'id' => $position->id,
                'name' => $position->position_name,
                'reports_to' => $position->reports_to_id ? Position::whereKey($position->reports_to_id)->value('position_name') : null,
            ],
            'kpis' => PerformanceKpi::where('position_id', $position->id)->ordered()->get()->map(fn (PerformanceKpi $kpi) => [
                'id' => $kpi->id,
                'name' => $kpi->name,
                'description' => $kpi->description,
                'weight' => $kpi->weight,
                'sort_order' => $kpi->sort_order,
                'is_active' => $kpi->is_active,
                'used' => $kpi->isUsed(),
                'is_starter' => $kpi->is_starter,
                'measure_key' => $kpi->measure_key,
                'measure_label' => PerformanceMeasures::exists($kpi->measure_key) ? PerformanceMeasures::catalogue()[$kpi->measure_key]['label'] : null,
                'target_value' => $kpi->target_value,
            ])->values(),
            'measures' => PerformanceMeasures::options(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->allow();

        $data = $this->validated($request);
        $position = Position::findOrFail($data['position_id']);
        $rebalance = $request->boolean('rebalance');

        // Sharing the rest out leaves the others whatever the new criterion does not take, so it cannot take all of it
        if ($rebalance && $data['weight'] >= PerformanceKpi::WEIGHT_TOTAL) {
            throw ValidationException::withMessages(['weight' => ['A weight of 100 leaves nothing for the other criteria. Give it less, or untick sharing the rest out.']]);
        }

        $shared = 0;
        $kpi = DB::transaction(function () use ($data, $position, $rebalance, &$shared) {
            if ($rebalance) {
                $shared = $this->shareOut($position->id, PerformanceKpi::WEIGHT_TOTAL - $data['weight']);
            }

            return PerformanceKpi::create($data + [
                // Numbered 1, 2, 3 and so on when HR leaves Order blank; it only decides the order they are shown in
                'sort_order' => $data['sort_order'] ?? (((int) PerformanceKpi::where('position_id', $position->id)->max('sort_order')) + 1),
                'is_active' => true,
                'created_by' => Auth::id(),
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => "{$kpi->name} was added to {$position->position_name}.".($shared > 0 ? ($shared === 1 ? ' The other weight was' : " The other {$shared} weights were").' shared out so the total stays 100%.' : ''),
            'id' => $kpi->id,
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->allow();

        $kpi = PerformanceKpi::findOrFail($id);
        $data = $this->validated($request, $kpi);
        // A criterion stays with its position; copy it to move it somewhere else
        unset($data['position_id']);
        $kpi->update($data);

        return response()->json(['success' => true, 'message' => "{$kpi->name} was updated. Reviews already published keep what they had."]);
    }

    public function toggle(int $id): JsonResponse
    {
        $this->allow();

        $kpi = PerformanceKpi::findOrFail($id);
        $kpi->update(['is_active' => ! $kpi->is_active]);

        return response()->json([
            'success' => true,
            'is_active' => $kpi->is_active,
            'message' => $kpi->is_active
                ? "{$kpi->name} is on again and will be in the next cycle you publish."
                : "{$kpi->name} is switched off. It will not be in the next cycle you publish, and reviews already published keep it.",
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $this->allow();

        $kpi = PerformanceKpi::findOrFail($id);
        $used = PerformanceReviewItem::where('kpi_id', $kpi->id)->count();
        if ($used > 0) {
            return response()->json([
                'success' => false,
                'error' => "Cannot delete {$kpi->name} because ".$used.($used === 1 ? ' review was' : ' reviews were').' made with it. Switch it off instead.',
            ], 422);
        }

        $kpi->delete();

        return response()->json(['success' => true, 'message' => "{$kpi->name} was deleted."]);
    }

    /**
     * The criteria library for a position: every built-in measure as a ready-made criterion, the ones that suit this position
     * first, with where its data comes from and whether the position already has one measured that way.
     */
    public function library(Request $request): JsonResponse
    {
        $this->allow();

        $position = Position::find((int) $request->query('position_id'));
        if (! $position) {
            return response()->json(['success' => false, 'error' => 'Choose a position.'], 422);
        }

        $have = PerformanceKpi::where('position_id', $position->id)->whereNotNull('measure_key')->pluck('measure_key')->all();
        $entries = array_map(fn (array $entry) => $entry + ['already_added' => in_array($entry['key'], $have, true)], PerformanceMeasures::library(PerformanceStarterKpisSeeder::templateKeyFor($position->position_name)));

        return response()->json(['success' => true, 'position' => $position->position_name, 'entries' => $entries]);
    }

    /** What a measure would show today for the people who hold the position, so HR sees it calculate before adding it. */
    public function preview(Request $request): JsonResponse
    {
        $this->allow();

        $data = $request->validate([
            'position_id' => 'required|integer|exists:sys_set_staff_positions,id',
            'measure_key' => ['required', 'string', function ($attribute, $value, $fail) {
                if (! PerformanceMeasures::exists($value)) {
                    $fail('Choose one of the measures in the list.');
                }
            }],
            'target_value' => 'nullable|numeric|min:0|max:1000000',
        ]);

        $preview = app(PerformanceMeasures::class)->preview((int) $data['position_id'], $data['measure_key'], isset($data['target_value']) && $data['target_value'] !== '' ? (float) $data['target_value'] : null);

        return response()->json(['success' => true] + $preview);
    }

    /** Shares the weights of the switched-on criteria of a position out in proportion so they total 100%. */
    public function balance(Request $request): JsonResponse
    {
        $this->allow();

        $data = $request->validate(['position_id' => 'required|integer|exists:sys_set_staff_positions,id']);
        $active = PerformanceKpi::where('position_id', $data['position_id'])->active()->get();
        if ($active->isEmpty()) {
            return response()->json(['success' => false, 'error' => 'This position has no criteria switched on.'], 422);
        }
        if (PerformanceKpi::weightsAddUp(round((float) $active->sum('weight'), 2))) {
            return response()->json(['success' => true, 'changed' => 0, 'message' => 'The switched-on weights already total 100%.']);
        }

        $changed = DB::transaction(fn () => $this->shareOut((int) $data['position_id'], PerformanceKpi::WEIGHT_TOTAL));

        return response()->json(['success' => true, 'changed' => $changed, 'message' => 'The switched-on weights were shared out in proportion and now total 100%.']);
    }

    /**
     * Gives the switched-on criteria of a position new weights, in proportion to what they have, adding up to $total. One by one, so
     * each change is written to the audit log. Returns how many criteria were there to share among.
     */
    private function shareOut(int $positionId, float $total): int
    {
        $active = PerformanceKpi::where('position_id', $positionId)->active()->ordered()->get();
        if ($active->isEmpty()) {
            return 0;
        }

        $new = PerformanceWeights::share($active->pluck('weight', 'id')->all(), $total);
        foreach ($active as $kpi) {
            if (abs($new[$kpi->id] - (float) $kpi->weight) > 0.0001) {
                $kpi->update(['weight' => $new[$kpi->id]]);
            }
        }

        return $active->count();
    }

    /**
     * Switches on the starter criteria of a position (the ones loaded for HR to start from), but only when the position has
     * nothing switched on yet, so a starter set never gets added to criteria HR already chose and tips the weights over 100.
     */
    public function switchOnStarters(Request $request): JsonResponse
    {
        $this->allow();

        $data = $request->validate(['position_id' => 'required|integer|exists:sys_set_staff_positions,id']);

        if (PerformanceKpi::where('position_id', $data['position_id'])->active()->exists()) {
            return response()->json(['success' => false, 'error' => 'This position already has criteria switched on. Switch the starter ones on one by one instead.'], 422);
        }

        // One by one, so each switch-on is written to the audit log like the switch beside a single criterion
        $count = 0;
        foreach (PerformanceKpi::where('position_id', $data['position_id'])->starter()->where('is_active', false)->get() as $kpi) {
            $kpi->update(['is_active' => true]);
            $count++;
        }
        if ($count === 0) {
            return response()->json(['success' => false, 'error' => 'This position has no starter criteria waiting.'], 422);
        }

        return response()->json([
            'success' => true,
            'count' => $count,
            'message' => $count.($count === 1 ? ' starter criterion is' : ' starter criteria are').' switched on. Check the weights and targets, then they will be in the next cycle you publish.',
        ]);
    }

    /** Copies the active criteria of one position to another, skipping any the other already has by the same name. */
    public function copy(Request $request): JsonResponse
    {
        $this->allow();

        $data = $request->validate([
            'from_position_id' => 'required|integer|exists:sys_set_staff_positions,id',
            'to_position_id' => 'required|integer|exists:sys_set_staff_positions,id|different:from_position_id',
        ]);

        $have = PerformanceKpi::where('position_id', $data['to_position_id'])->pluck('name')->map(fn ($name) => mb_strtolower($name))->all();
        $next = ((int) PerformanceKpi::where('position_id', $data['to_position_id'])->max('sort_order')) + 1;
        $copied = 0;

        foreach (PerformanceKpi::where('position_id', $data['from_position_id'])->active()->ordered()->get() as $kpi) {
            if (in_array(mb_strtolower($kpi->name), $have, true)) {
                continue;
            }
            PerformanceKpi::create([
                'position_id' => $data['to_position_id'],
                'name' => $kpi->name,
                'description' => $kpi->description,
                'weight' => $kpi->weight,
                'sort_order' => $next,
                'is_active' => true,
                'created_by' => Auth::id(),
                'measure_key' => $kpi->measure_key,
                'target_value' => $kpi->target_value,
            ]);
            $next += 1;
            $copied++;
        }

        return response()->json([
            'success' => true,
            'copied' => $copied,
            'message' => $copied === 0 ? 'Nothing to copy: that position has no criteria, or this one already has them all.' : $copied.($copied === 1 ? ' criterion was' : ' criteria were').' copied.',
        ]);
    }

    private function validated(Request $request, ?PerformanceKpi $kpi = null): array
    {
        $data = $request->validate([
            'position_id' => [$kpi ? 'nullable' : 'required', 'integer', 'exists:sys_set_staff_positions,id'],
            'name' => ['required', 'string', 'max:150', function ($attribute, $value, $fail) use ($request, $kpi) {
                // "attendance" and "Attendance" are the same criterion on one position
                $positionId = $kpi ? $kpi->position_id : (int) $request->input('position_id');
                $taken = PerformanceKpi::where('position_id', $positionId)->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($value))])
                    ->when($kpi, fn ($query) => $query->where('id', '!=', $kpi->id))->exists();
                if ($taken) {
                    $fail('This position already has a criterion with this name.');
                }
            }],
            'description' => 'nullable|string|max:1000',
            'weight' => 'nullable|numeric|min:0.01|max:100',
            'sort_order' => 'nullable|integer|min:0|max:65000',
            'measure_key' => ['nullable', 'string', function ($attribute, $value, $fail) {
                if ($value !== null && $value !== '' && ! PerformanceMeasures::exists($value)) {
                    $fail('Choose one of the measures in the list.');
                }
            }],
            'target_value' => 'nullable|numeric|min:0|max:1000000',
        ]);

        // A measured criterion has a target (the measure's usual one when HR leaves it empty); a plain rating has none
        $measure = isset($data['measure_key']) && $data['measure_key'] !== '' ? $data['measure_key'] : null;
        $target = null;
        if ($measure) {
            $definition = PerformanceMeasures::catalogue()[$measure];
            $target = isset($data['target_value']) && $data['target_value'] !== '' ? (float) $data['target_value'] : $definition['target'];
            if ($definition['unit'] === 'percent' && $target > 100) {
                throw ValidationException::withMessages(['target_value' => ['A percentage target cannot be more than 100.']]);
            }
        }

        return [
            'position_id' => $data['position_id'] ?? null,
            'name' => trim($data['name']),
            'description' => isset($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null,
            'weight' => isset($data['weight']) && $data['weight'] !== '' ? (float) $data['weight'] : 1.0,
            'measure_key' => $measure,
            'target_value' => $target,
        ] + (isset($data['sort_order']) ? ['sort_order' => (int) $data['sort_order']] : []);
    }
}
