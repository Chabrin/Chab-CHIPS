<?php

namespace App\Http\Controllers;

use App\Services\ReturnThresholdOverrideService;
use App\Services\UnitChangeEffects;
use App\Services\UnitChangeService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Overrides of the 85% rule, asked for from the details page of a draft return. The approval itself happens in
 * Unit Change Approvals; nothing here changes the return.
 */
class ReturnThresholdOverrideController extends Controller
{
    private ReturnThresholdOverrideService $overrides;
    private UnitChangeService $unitChanges;

    /**
     * Inject the override rules and the approval request service.
     */
    public function __construct(ReturnThresholdOverrideService $overrides, UnitChangeService $unitChanges) {
        $this->overrides = $overrides;
        $this->unitChanges = $unitChanges;
    }

    /**
     * What the return details page shows for overrides: the button per rent line and the banner above the lines.
     */
    public function state(Request $request, $id) {
        try {
            $return = DB::table('cb_returns_summary')->where('id', decrypt($id))->first();
        } catch (DecryptException $e) {
            $return = null;
        }
        abort_unless($return, 404);

        return response()->json(['success' => true] + $this->overrides->pageData($request->user(), $return));
    }

    /**
     * Ask for an override of one rent line. The request goes to the first approver of the Threshold Override flow.
     */
    public function store(Request $request, $lineId) {
        $data = $request->validate(['direction' => 'required|in:release,withhold', 'reason' => 'required|string|min:5|max:1500']);
        try {
            $line = (int) decrypt($lineId);
        } catch (DecryptException $e) {
            abort(404);
        }
        $details = $this->overrides->prepareRequest($request->user(), $line, $data['direction'], $data['reason']);
        $change = $this->unitChanges->submitPrepared($request->user(), ReturnThresholdOverrideService::KIND, $details, UnitChangeEffects::today());

        return response()->json([
            'success' => true,
            'message' => 'Override request ' . $change->reference() . ' sent for approval. The return does not change until the last approval.',
            'reference' => $change->reference(),
            'url' => route('unit-changes.show', $change->id),
        ]);
    }
}
