<?php

namespace App\Http\Controllers;

use App\Services\ReturnApprovalSetupService;
use Illuminate\Http\Request;

class ReturnApprovalSetupController extends Controller
{
    public function publish(Request $request, ReturnApprovalSetupService $workflows)
    {
        abort_unless($workflows->canManage($request->user()), 403);
        $data = $request->validate(['version' => 'required|integer', 'steps' => 'required|array|min:1|max:11', 'steps.*.role_id' => 'required|integer']);
        $version = $workflows->publish(array_column($data['steps'], 'role_id'), $data['version'], $request->user());
        if ($request->expectsJson()) return response()->json(['success' => true, 'version' => $version->number]);
        return redirect(route('tenant-reviews.setup') . '#returns-approval')->with('success', 'Returns approval version ' . $version->number . ' published.');
    }
}
