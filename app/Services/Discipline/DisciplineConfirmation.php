<?php

namespace App\Services\Discipline;

use App\Jobs\SendDisciplineNotification;
use App\Models\DisciplineCase;
use App\Models\DisciplineCaseClosure;
use App\Models\User;

/**
 * Confirming a new case that is with HR, or turning it down, from the Maker-Checker page. It is the same case, the same timeline and the same
 * closing as on the case page, so the page cannot leave a case in a state the tracker does not know (a status with no step, no closure, no entry).
 * A case at a department needs no confirmation: its head registers it at step 2.
 */
class DisciplineConfirmation
{
    public function __construct(private DisciplineAccess $access, private DisciplineStage $stage, private DisciplineHandling $handling)
    {
    }

    /** Null when the case was confirmed, otherwise why not. */
    public function confirm(DisciplineCase $case, ?User $user): ?string
    {
        if ($reason = $this->refusal($case, $user)) {
            return $reason;
        }
        $case->update(['current_status_id' => 5]);
        $this->handling->log($case, 'Case Confirmed', 'Case confirmed by ' . ($user->name ?? 'a user') . '. HR registers it at step 2.', $user?->id);
        SendDisciplineNotification::dispatch($case, 2, 'case_confirmed')->afterCommit();

        return null;
    }

    /** Null when the case was turned down and closed, otherwise why not. The reason is written on the closure. */
    public function reject(DisciplineCase $case, ?User $user, ?string $reason = null): ?string
    {
        if ($refusal = $this->refusal($case, $user)) {
            return $refusal;
        }
        $notes = 'Not taken forward when confirming the case, by ' . ($user->name ?? 'a user') . (trim((string) $reason) !== '' ? ': ' . trim($reason) : '.');
        DisciplineCaseClosure::create([
            'case_id' => $case->id, 'closure_date' => now(), 'closure_reason' => 'No Case to Answer', 'closure_notes' => $notes, 'closed_by' => $user?->id,
        ]);
        $this->handling->log($case, 'Case Rejected', $notes, $user?->id);
        $case->update(['current_step' => 14, 'current_status_id' => DisciplineStage::CLOSED_STATUS, 'closed_at' => now(), 'closed_by' => $user?->id]);
        SendDisciplineNotification::dispatch($case, 2, 'case_rejected')->afterCommit();

        return null;
    }

    private function refusal(DisciplineCase $case, ?User $user): ?string
    {
        return $this->access->refusal($user, 'confirm', $case) ?? $this->stage->refusal('confirm', $case);
    }
}
