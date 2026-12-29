<?php

namespace App\Services\Discipline;

use App\Models\DisciplineCase;
use App\Models\DisciplineHearing;
use App\Models\DisciplineInvestigator;
use App\Models\Notification;
use App\Models\User;
use App\Services\SalaryAdvances\AdvanceNotifications;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;

/**
 * Telling people about a disciplinary case: on the bell only. No email and no SMS. The letters themselves (show cause, hearing notice, decision)
 * are printed or downloaded from the case. The bell says what happened and to which case, not the allegation itself.
 */
class DisciplineNotices
{
    public function __construct(private DisciplineAccess $access)
    {
    }

    public function send(DisciplineCase $case, string $type): int
    {
        $sent = 0;
        foreach ($this->messages($case, $type) as [$users, $message, $forEmployee]) {
            foreach ($users as $user) {
                Notification::create([
                    'type' => 'Discipline', 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id, 'title' => 'Disciplinary case ' . $case->case_number,
                    'message' => $message, 'action_url' => $forEmployee ? route('self-service.my-disciplinary-cases', [], false) : route('discipline.tracker.show', Crypt::encrypt($case->id), false),
                    'data' => ['case_id' => $case->id, 'event' => $type],
                ]);
                $sent++;
            }
        }

        return $sent;
    }

    /** @return array<int, array{0: Collection, 1: string, 2: bool}> who, what they are told, and whether they are the employee */
    private function messages(DisciplineCase $case, string $type): array
    {
        $number = $case->case_number;
        $name = $case->staff?->full_names ?? 'an employee';
        $employee = fn () => $this->employee($case);
        $hr = fn () => $this->withoutEmployee($this->role('hr_manager'), $case);
        // The head of department the case was sent to (it stays theirs to read after it moves to HR), and whoever runs it now
        $head = fn () => $this->withoutEmployee($this->usersOfStaff([$case->head_staff_id]), $case);
        $atDepartment = app(DisciplineHandling::class)->atDepartment($case);
        $handlers = fn () => $atDepartment ? $head() : $hr();
        $headName = $case->head?->full_names ?? 'the head of department';
        $why = $case->escalation_reason ? " Reason: {$case->escalation_reason}" : '';
        $deadline = $case->showCauseNotice?->response_deadline?->format('d M Y, h:i A');

        return match ($type) {
            'incident_reported' => $atDepartment
                ? [[$head(), "A complaint about {$name} was sent to you. Open case {$number} and register it.", false], [$hr(), "A complaint about {$name} (case {$number}) was sent to {$headName}, head of department.", false]]
                : [[$hr(), "A complaint about {$name} was filed and waits to be registered.", false]],
            'case_confirmed' => [[$this->reporter($case), "The complaint about {$name} was confirmed and the case is open ({$number}).", false]],
            'case_registered' => [[$this->reporter($case), "The complaint about {$name} was registered.", false]],
            'case_rejected' => [[$this->reporter($case), "The complaint about {$name} was not taken forward.", false]],
            'investigator_assigned' => [[$this->withoutEmployee($this->investigators($case), $case), "You are the investigator of case {$number} ({$name}).", false]],
            'investigation_opened' => [[$employee(), "An investigation has been opened about you (case {$number}).", true]],
            'investigation_suspension' => [[$employee(), 'You are suspended on full pay while the matter is investigated.', true], [$hr(), "{$name} was suspended pending investigation.", false]],
            'suspension_lifted' => [[$employee(), 'Your suspension has been lifted.', true], [$hr(), "The suspension of {$name} was lifted.", false]],
            'show_cause_issued' => [[$employee(), 'A show cause letter has been issued to you. Reply' . ($deadline ? " by {$deadline}" : '') . ' under My Disciplinary Cases.', true]],
            'extension_requested' => [[$handlers(), "{$name} asked for more time to answer the show cause letter.", false]],
            'deadline_extended' => [[$employee(), 'The deadline for your response has changed' . ($deadline ? " to {$deadline}" : '') . '.', true]],
            'employee_response_received' => [[$handlers()->merge($this->withoutEmployee($this->investigators($case), $case))->unique('id'), "{$name} has answered the show cause letter.", false]],
            'hearing_scheduled' => [
                [$employee(), 'A disciplinary hearing has been scheduled. Read the hearing notice under My Disciplinary Cases.', true],
                [$this->withoutEmployee($this->committee($case), $case), "You are on the hearing committee of case {$number} ({$name}).", false],
            ],
            'outcome_decided' => array_merge(
                [[$employee(), 'A decision has been made. Read the decision letter under My Disciplinary Cases.', true]],
                $atDepartment ? [[$hr(), "A decision was recorded in case {$number} ({$name}) by {$headName}. HR checks the case at step 13.", false]] : []
            ),
            'appeal_filed' => [[$hr()->merge($head())->merge($this->withoutEmployee($this->role('directors'), $case))->unique('id'), "{$name} has appealed the decision in case {$number}.", false]],
            'appeal_decided' => [[$employee(), 'Your appeal has been decided. See My Disciplinary Cases.', true], [$hr()->merge($head())->unique('id'), "The appeal of {$name} has been decided.", false]],
            'training_assigned' => [[$employee(), 'Training has been assigned to you after your disciplinary case.', true]],
            'case_closed' => [[$employee(), "Case {$number} has been closed.", true], [$hr()->merge($head())->unique('id'), "Case {$number} ({$name}) has been closed.", false]],
            'case_escalated' => [
                [$hr(), "Case {$number} ({$name}) was passed to HR and needs you." . $why, false],
                [$head(), "Case {$number} ({$name}) is with HR now. You can still read it." . $why, false],
            ],
            'case_taken_over' => [[$head(), "HR has taken over case {$number} ({$name}). You can still read it." . $why, false]],
            default => [],
        };
    }

    private function usersOfStaff(iterable $staffIds): Collection
    {
        return app(AdvanceNotifications::class)->usersOfStaff($staffIds);
    }

    private function employee(DisciplineCase $case): Collection
    {
        return $this->usersOfStaff([$case->staff_id]);
    }

    private function role(string $role): Collection
    {
        return User::query()->where(fn ($q) => $q->whereNull('block')->orWhere('block', 0))->whereHas('roles', fn ($q) => $q->where('name', $role))->get();
    }

    private function reporter(DisciplineCase $case): Collection
    {
        return $this->withoutEmployee(User::whereKey($case->created_by)->get(), $case);
    }

    private function investigators(DisciplineCase $case): Collection
    {
        return $this->usersOfStaff(DisciplineInvestigator::where('case_id', $case->id)->pluck('investigator_id'));
    }

    private function committee(DisciplineCase $case): Collection
    {
        $ids = DisciplineHearing::where('case_id', $case->id)->get()->flatMap(fn (DisciplineHearing $hearing) => $this->access->committeeOf($hearing));

        return $this->usersOfStaff($ids);
    }

    /** Messages for HR and others must not reach the person the case is about, even if they hold that role. */
    private function withoutEmployee(Collection $users, DisciplineCase $case): Collection
    {
        return $users->reject(fn (User $user) => $this->access->isAccused($user, $case))->values();
    }
}
