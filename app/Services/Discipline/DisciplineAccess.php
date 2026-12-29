<?php

namespace App\Services\Discipline;

use App\Models\DisciplineCase;
use App\Models\DisciplineHearing;
use App\Models\DisciplineInvestigator;
use App\Models\User;

/**
 * Who may do what on a disciplinary case. A case is handled at the department or by HR (see DisciplineHandling):
 *   the head of department  runs a case at the department, steps 2 to 12; can escalate it to HR; reads it once it is with HR
 *   HR (update_discipline_records)  runs a case that is with HR; reads every case; runs steps 13 and 14 as the checker; can take a case over
 *   the assigned investigator       that case only: evidence, statements, notes, findings
 *   the hearing committee           that hearing only: minutes and signing them
 *   the accused employee            their own case only: reply, ask for more time, appeal, read their letters
 *   Directors (decide_discipline_appeals)  appeals, never on a decision they made
 * Nobody acts as head, HR, investigator or committee on a case against themselves.
 */
class DisciplineAccess
{
    public function staffId(?User $user): int
    {
        if (!$user) {
            return 0;
        }

        return (int) ($user->staff_id ?: $user->staffLink?->staff_id);
    }

    public function isAccused(?User $user, DisciplineCase $case): bool
    {
        $staffId = $this->staffId($user);

        return $staffId > 0 && $staffId === (int) $case->staff_id;
    }

    private function handling(): DisciplineHandling
    {
        return app(DisciplineHandling::class);
    }

    private function isHr(?User $user): bool
    {
        return $user !== null && $user->isAbleTo('update_discipline_records');
    }

    /** The head (or alternate) the case was sent to, whether or not it is still with them. */
    public function isHandler(?User $user, DisciplineCase $case): bool
    {
        return $user !== null && !$this->isAccused($user, $case) && $this->handling()->isHandler($this->staffId($user), $case);
    }

    /**
     * May run the steps of this case. Without a case: is the person HR. With one: the head while it is at the department, HR while it is
     * with HR. HR can read a department's case but not run it.
     */
    public function runs(?User $user, ?DisciplineCase $case = null): bool
    {
        if ($user === null || ($case && $this->isAccused($user, $case))) {
            return false;
        }
        if (!$case) {
            return $this->isHr($user);
        }

        return $this->handling()->atDepartment($case) ? $this->isHandler($user, $case) : $this->isHr($user);
    }

    /** HR only: suspending and the exit. At a department the head asks for them by escalating the case. */
    public function runsAsHr(?User $user, DisciplineCase $case): bool
    {
        return $this->isHr($user) && !$this->isAccused($user, $case) && !$this->handling()->atDepartment($case);
    }

    /**
     * The checker of steps 13 and 14 is HR. At a department it must be someone else than the head who ran the case, even if the head also
     * works in HR.
     */
    public function checks(?User $user, DisciplineCase $case): bool
    {
        if (!$this->isHr($user) || $this->isAccused($user, $case)) {
            return false;
        }

        return !$this->handling()->atDepartment($case) || !$this->isHandler($user, $case);
    }

    /** Closing early (withdrawn, settled, no grounds) is part of running the case; the closing at step 14 is the checker's. */
    public function closes(?User $user, DisciplineCase $case): bool
    {
        return (int) $case->current_step >= 13 ? $this->checks($user, $case) : $this->runs($user, $case);
    }

    public function canEscalate(?User $user, DisciplineCase $case): bool
    {
        return $this->handling()->atDepartment($case) && $this->isHandler($user, $case);
    }

    public function canTakeOver(?User $user, DisciplineCase $case): bool
    {
        return $this->handling()->atDepartment($case) && $this->isHr($user) && !$this->isAccused($user, $case);
    }

    /** May confirm a new case (or turn it down) from the Maker-Checker page: the head at a department, HR when it is with HR. */
    public function canConfirm(?User $user, DisciplineCase $case): bool
    {
        return $this->runs($user, $case);
    }

    public function isInvestigator(?User $user, DisciplineCase $case): bool
    {
        $staffId = $this->staffId($user);

        return $staffId > 0 && !$this->isAccused($user, $case) && DisciplineInvestigator::where('case_id', $case->id)->where('investigator_id', $staffId)->exists();
    }

    public function isCommittee(?User $user, DisciplineCase $case): bool
    {
        $staffId = $this->staffId($user);
        if ($staffId <= 0 || $this->isAccused($user, $case)) {
            return false;
        }

        return DisciplineHearing::where('case_id', $case->id)->get()->contains(fn (DisciplineHearing $hearing) => in_array($staffId, $this->committeeOf($hearing), true));
    }

    /** @return int[] the staff ids of the chairperson and the panel */
    public function committeeOf(DisciplineHearing $hearing): array
    {
        $panel = $hearing->panel_members;
        if (is_string($panel)) {
            $panel = json_decode($panel, true);
        }

        return array_values(array_unique(array_filter(array_map('intval', array_merge([$hearing->chairperson_id], (array) $panel)))));
    }

    /** May open the case file (the accused does not: they see their own page and letters). HR reads every case; the head reads the cases sent to them. */
    public function canView(?User $user, DisciplineCase $case): bool
    {
        if (!$user || $this->isAccused($user, $case)) {
            return false;
        }

        return $this->isHr($user) || $user->isAbleTo('read_discipline_records') || $user->isAbleTo('decide_discipline_appeals')
            || $this->isHandler($user, $case) || $this->isInvestigator($user, $case) || $this->isCommittee($user, $case);
    }

    public function canDecideAppeals(?User $user, ?DisciplineCase $case = null): bool
    {
        if (!$user || !$user->isAbleTo('decide_discipline_appeals')) {
            return false;
        }
        if (!$case) {
            return true;
        }
        if ($this->isAccused($user, $case)) {
            return false;
        }
        // An appeal is heard by someone else than whoever made or recorded the decision
        $outcome = $case->outcome()->first();
        if (!$outcome) {
            return true;
        }
        $staffId = $this->staffId($user);

        return (int) $outcome->recorded_by !== (int) $user->id && ($staffId === 0 || (int) $outcome->decided_by !== $staffId);
    }

    /**
     * One question for the gate: null when allowed, otherwise the reason in words.
     *
     * @param  string  $who  run, hr_run, checker, close, escalate, take_over, confirm, investigate, hear, respond, accused, view, letters, decide_appeal or list_appeals
     */
    public function refusal(?User $user, string $who, ?DisciplineCase $case): ?string
    {
        if (!$user) {
            return 'Sign in first.';
        }
        $own = $case && $this->isAccused($user, $case);
        $allowed = match ($who) {
            'run', 'confirm' => $this->runs($user, $case),
            'hr_run' => $case && $this->runsAsHr($user, $case),
            'checker' => $case && $this->checks($user, $case),
            'close' => $case && $this->closes($user, $case),
            'escalate' => $case && $this->canEscalate($user, $case),
            'take_over' => $case && $this->canTakeOver($user, $case),
            'investigate' => $this->runs($user, $case) || ($case && $this->isInvestigator($user, $case)),
            'hear' => $this->runs($user, $case) || ($case && $this->isCommittee($user, $case)),
            'respond' => $own || $this->runs($user, $case),
            'accused' => $own,
            'view' => $case && $this->canView($user, $case),
            'letters' => $case && ($own || $this->canView($user, $case)),
            'decide_appeal' => $this->canDecideAppeals($user, $case),
            'list_appeals' => $user->isAbleTo('decide_discipline_appeals') || $this->runs($user),
            default => false,
        };
        if ($allowed) {
            return null;
        }
        if ($own && !in_array($who, ['respond', 'accused', 'letters', 'list_appeals'], true)) {
            return 'This case is about you, so you cannot act on it. You can reply, ask for more time and appeal under My Disciplinary Cases.';
        }

        return $this->reason($user, $who, $case);
    }

    /** Why not, in words: with the department it is that the case is somewhere else, which is more useful than "only HR can". */
    private function reason(User $user, string $who, ?DisciplineCase $case): string
    {
        if ($case && in_array($who, ['run', 'confirm', 'hr_run', 'checker', 'close', 'escalate', 'take_over', 'investigate', 'hear'], true)) {
            $department = $this->handling()->atDepartment($case);
            $head = $case->head?->full_names;
            if ($who === 'escalate') {
                return $department ? 'Only the head of department who handles this case can escalate it.' : 'This case is already with HR.';
            }
            if ($who === 'take_over') {
                return $department ? 'Only HR can take a case over.' : 'This case is already with HR.';
            }
            if ($who === 'hr_run') {
                return $department ? 'Suspension and the exit are done by HR. Escalate the case to HR to use them.' : 'Only HR can do this.';
            }
            if ($who === 'checker' || ($who === 'close' && (int) $case->current_step >= 13)) {
                return $this->isHandler($user, $case) && $department
                    ? 'You ran this case, so HR checks it: someone else in HR has to do this step.'
                    : 'Only HR can do this: it is the checking of the case.';
            }
            if ($department && $this->isHr($user)) {
                return 'This case is with the head of department' . ($head ? " ({$head})" : '') . '. HR can read it and can take it over from the case page.';
            }
            if ($department) {
                return 'This case is handled by the head of department' . ($head ? " ({$head})" : '') . '.';
            }
            if ($this->isHandler($user, $case)) {
                return 'This case was escalated to HR. You can still read it, but HR runs it now.';
            }
        }

        return match ($who) {
            'run', 'confirm', 'hr_run', 'checker', 'close', 'take_over' => 'Only HR can do this.',
            'investigate' => 'Only the head of department or HR who handles this case, or its investigator, can do this.',
            'hear' => 'Only the head of department or HR who handles this case, or its hearing committee, can do this.',
            'respond', 'accused' => 'Only the employee the case is about can do this.',
            'decide_appeal' => 'Appeals are decided by a Director who did not make the decision.',
            default => 'You do not have access to this disciplinary case.',
        };
    }
}
