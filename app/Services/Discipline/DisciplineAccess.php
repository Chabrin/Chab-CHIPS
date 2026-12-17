<?php

namespace App\Services\Discipline;

use App\Models\DisciplineCase;
use App\Models\DisciplineHearing;
use App\Models\DisciplineInvestigator;
use App\Models\User;

/**
 * Who may do what on a disciplinary case:
 *   HR (update_discipline_records)   runs every step
 *   the assigned investigator        that case only: evidence, statements, notes, findings
 *   the hearing committee            that hearing only: minutes and signing them
 *   the accused employee             their own case only: reply, ask for more time, appeal, read their letters
 *   Directors (decide_discipline_appeals)  appeals, never on a decision they made
 * Nobody acts as HR, investigator or committee on a case against themselves.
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

    public function runs(?User $user, ?DisciplineCase $case = null): bool
    {
        return $user !== null && $user->isAbleTo('update_discipline_records') && (!$case || !$this->isAccused($user, $case));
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

    /** May open the case file (the accused does not: they see their own page and letters). */
    public function canView(?User $user, DisciplineCase $case): bool
    {
        if (!$user || $this->isAccused($user, $case)) {
            return false;
        }

        return $this->runs($user, $case) || $user->isAbleTo('read_discipline_records') || $user->isAbleTo('decide_discipline_appeals')
            || $this->isInvestigator($user, $case) || $this->isCommittee($user, $case);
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
     * @param  string  $who  run, investigate, hear, respond, accused, view, letters, decide_appeal or list_appeals
     */
    public function refusal(?User $user, string $who, ?DisciplineCase $case): ?string
    {
        if (!$user) {
            return 'Sign in first.';
        }
        $own = $case && $this->isAccused($user, $case);
        $allowed = match ($who) {
            'run' => $this->runs($user, $case),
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
        if ($own && in_array($who, ['run', 'investigate', 'hear', 'view', 'decide_appeal'], true)) {
            return 'This case is about you, so you cannot act on it. You can reply, ask for more time and appeal under My Disciplinary Cases.';
        }

        return match ($who) {
            'run' => 'Only HR can do this.',
            'investigate' => 'Only HR or the investigator of this case can do this.',
            'hear' => 'Only HR or the hearing committee of this case can do this.',
            'respond', 'accused' => 'Only the employee the case is about can do this.',
            'decide_appeal' => 'Appeals are decided by a Director who did not make the decision.',
            default => 'You do not have access to this disciplinary case.',
        };
    }
}
