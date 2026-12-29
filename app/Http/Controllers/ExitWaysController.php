<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequiresPermission;
use App\Models\ExitWay;
use App\Services\Exits\ExitTypes;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Human Resource > Employee Termination > Ways of leaving: the list HR picks from under "How they are leaving". HR adds its own ways, renames
 * them, says whether notice is expected, whether supporting documents are compulsory and whether the person is sent a notice to clear, and switches them on or off. Policy, so only the people
 * in config('exits.hr_roles') (the HR manager and the directors) can open it. The rules are in App\Services\Exits\ExitWays.
 */
class ExitWaysController extends Controller implements HasMiddleware
{
    private const FIELDS = ['name', 'hint', 'expects_notice', 'requires_documents', 'sends_clearance_notice', 'is_active', 'sort_order'];

    public static function middleware(): array
    {
        return [new Middleware(RequiresPermission::make('update_employee_terminations'))];
    }

    private function allow(): void
    {
        abort_unless(Auth::user()?->hasRole(config('exits.hr_roles', [])), 403, 'Only the HR manager and the directors can change the ways of leaving.');
    }

    public function index()
    {
        $this->allow();

        return view('staff.employee_termination.ways', [
            'ways' => ExitWay::orderBy('sort_order')->orderBy('id')->get(),
            'usage' => ExitTypes::ways()->usage(),
        ]);
    }

    public function store(Request $request)
    {
        $this->allow();
        try {
            $way = ExitTypes::ways()->create($request->only(self::FIELDS));
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput($request->only(self::FIELDS) + ['form_mode' => 'add']);
        }

        return redirect()->route('employee.termination.ways')->with('success', "{$way->name} was added. It can be chosen when an exit is started.");
    }

    public function update(Request $request, int $id)
    {
        $this->allow();
        $way = ExitWay::findOrFail($id);
        try {
            $way = ExitTypes::ways()->update($way, $request->only(self::FIELDS));
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput($request->only(self::FIELDS) + ['form_mode' => 'edit', 'form_id' => $id]);
        }

        return redirect()->route('employee.termination.ways')->with('success', "{$way->name} was saved. Exits already made keep their way of leaving.");
    }

    public function destroy(int $id)
    {
        $this->allow();
        $way = ExitWay::findOrFail($id);
        try {
            ExitTypes::ways()->delete($way);
        } catch (ValidationException $e) {
            return redirect()->route('employee.termination.ways')->with('error', collect($e->errors())->flatten()->first());
        }

        return redirect()->route('employee.termination.ways')->with('success', "{$way->name} was deleted.");
    }
}
