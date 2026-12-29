<?php

namespace App\Http\Middleware;

use App\Models\DisciplineAppeal;
use App\Models\DisciplineCase;
use App\Models\DisciplineDeadlineExtension;
use App\Services\Discipline\DisciplineAccess;
use App\Services\Discipline\DisciplineStage;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;

/**
 * One gate in front of every disciplinary action: may this person do it (the head of department, HR, the investigator, the committee or the
 * employee, depending on who handles the case), and may it be done now. An action that is not listed here is refused,
 * so a new one cannot be added without deciding who may use it.
 */
class DisciplineGate
{
    /** controller method => [who may, what has to be true about the case]. "open" is for any signed-in person. */
    public const RULES = [
        'index' => ['open', null], 'casesList' => ['open', null], 'createIncident' => ['open', null], 'storeIncident' => ['open', null],
        'show' => ['view', null], 'getTimeline' => ['view', null],
        'registerCase' => ['run', 'register'], 'assignInvestigator' => ['run', 'assign_investigator'],
        'suspendPendingInvestigation' => ['hr_run', 'suspend'], 'liftSuspension' => ['hr_run', null],
        'uploadEvidence' => ['investigate', 'evidence'], 'addWitnessStatement' => ['investigate', 'witness'], 'addInvestigationNote' => ['investigate', 'note'],
        'saveInvestigationReport' => ['investigate', 'findings'],
        'issueShowCause' => ['run', 'show_cause'], 'requestDeadlineExtension' => ['accused', 'extension'], 'extendResponseDeadline' => ['run', 'extend'],
        'reviewExtensionRequest' => ['run', null], 'lapsedDeadlinesReport' => ['run', null],
        'submitEmployeeResponse' => ['respond', 'response'], 'recordNoResponse' => ['run', 'no_response'],
        'scheduleHearing' => ['run', 'schedule_hearing'], 'recordHearingMinutes' => ['hear', 'minutes'], 'approveHearingMinutes' => ['hear', 'approve_minutes'],
        'saveFinalOutcome' => ['run', 'outcome'], 'fileAppeal' => ['accused', 'appeal'], 'appealsIndex' => ['list_appeals', null], 'decideAppeal' => ['decide_appeal', 'decide_appeal'],
        'startExit' => ['hr_run', 'start_exit'], 'assignTraining' => ['run', 'training'], 'updateDisciplinaryHistory' => ['checker', 'history'],
        'closeCase' => ['close', 'close'], 'skipStep' => ['run', 'skip'],
        'escalateCase' => ['escalate', 'escalate'], 'takeOverCase' => ['take_over', 'take_over'],
        'showCauseLetter' => ['letters', null], 'hearingNotice' => ['letters', null], 'generateDecisionLetter' => ['letters', null], 'implementationLetter' => ['letters', null],
        'downloadDocument' => ['open', null], // the file decides which case it belongs to; checked in the action
    ];

    public function __construct(private DisciplineAccess $access, private DisciplineStage $stage)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $method = $request->route()?->getActionMethod();
        $rule = self::RULES[$method] ?? null;
        if (!$rule) {
            return $this->refuse($request, 'This action is not available.', 403);
        }
        [$who, $action] = $rule;
        if ($who === 'open') {
            return $next($request);
        }
        $case = $this->caseOf($request, $method);
        $needsCase = !in_array($who, ['list_appeals', 'run'], true) || $action !== null;
        if ($needsCase && !$case) {
            return $this->refuse($request, 'Case not found.', 404);
        }
        if ($refusal = $this->access->refusal(Auth::user(), $who, $case)) {
            return $this->refuse($request, $refusal, 403);
        }
        if ($action && ($refusal = $this->stage->refusal($action, $case, $request))) {
            return $this->refuse($request, $refusal, 422);
        }

        return $next($request);
    }

    private function caseOf(Request $request, string $method): ?DisciplineCase
    {
        $route = $request->route();
        if ($method === 'reviewExtensionRequest') {
            return DisciplineDeadlineExtension::find($request->input('request_id'))?->case;
        }
        if ($method === 'decideAppeal') {
            return DisciplineAppeal::find($route->parameter('appealId'))?->case;
        }
        $id = $route->parameter('caseId') ?? $route->parameter('encryptedId') ?? $route->parameter('id') ?? $request->input('case_id');
        if ($id === null) {
            return null;
        }
        if (!is_numeric($id)) {
            try {
                $id = Crypt::decrypt($id);
            } catch (\Throwable) {
                return null;
            }
        }

        return DisciplineCase::find($id);
    }

    private function refuse(Request $request, string $reason, int $status)
    {
        if ($request->expectsJson() || $request->ajax() || !$request->isMethod('GET')) {
            return response()->json(['error' => $reason], $status);
        }
        if ($status === 404) {
            abort(404, $reason);
        }

        return redirect()->route('self-service.my-disciplinary-cases')->with('error', $reason);
    }
}
