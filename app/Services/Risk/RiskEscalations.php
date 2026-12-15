<?php

namespace App\Services\Risk;

use App\Models\Notification;
use App\Models\RiskEscalation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Escalating a Critical risk to the Risk Committee, and writing down what the committee decided.
 *
 * Escalating tells, on the bell and straight away, the Risk Committee, HR and the Directors (not the person who pressed the button). What the risk
 * looked like then is kept on the record. A measure has one open escalation at a time: until a decision is written down, pressing the button
 * again does nothing new. Once a decision is on record and the risk is still Critical, it can be escalated again.
 */
class RiskEscalations
{
    public const NOTE_MIN = 5;

    public const NOTE_MAX = 2000;

    public function tableExists(): bool
    {
        return Schema::hasTable('risk_escalations');
    }

    /** Every escalation, newest first. @return Collection<int, RiskEscalation> */
    public function all(): Collection
    {
        if (!$this->tableExists()) {
            return collect();
        }

        return RiskEscalation::orderByDesc('escalated_at')->orderByDesc('id')->get();
    }

    /** The escalation each measure shows on its card: the open one if there is one, otherwise the latest. @return Collection<string, RiskEscalation> */
    public function latestByMetric(): Collection
    {
        return $this->all()->groupBy('metric_key')->map(fn (Collection $rows) => $rows->first(fn (RiskEscalation $row) => $row->isOpen()) ?? $rows->first());
    }

    /**
     * Send a Critical measure to the Risk Committee.
     *
     * @param  array  $metric  the measure as the scorecard builds it
     */
    public function escalate(array $metric, RiskPeriod $period, ?User $by): RiskEscalation
    {
        if (($metric['rank'] ?? null) !== RiskRank::CRITICAL) {
            throw ValidationException::withMessages(['metric' => [$metric['name'] . ' is not Critical in this period, so there is nothing to escalate.']]);
        }
        $open = RiskEscalation::where('metric_key', $metric['key'])->whereNull('decision_note')->orderByDesc('id')->first();
        if ($open) {
            throw ValidationException::withMessages(['metric' => [$metric['name'] . ' was already escalated on ' . $open->escalated_at->format('d M Y') . ' and is waiting for the committee\'s decision.']]);
        }

        $escalation = DB::transaction(fn () => RiskEscalation::create([
            'metric_key' => $metric['key'], 'metric_name' => $metric['name'], 'figure' => trim(explode(' (', (string) $metric['display'], 2)[0]), 'working' => $metric['working'] ?? null,
            'red_line' => $metric['red_line'] ?? null, 'action' => $metric['action'] ?? null, 'period_from' => $period->from->toDateString(), 'period_to' => $period->to->toDateString(),
            'escalated_by' => $by?->id, 'escalated_by_name' => $by?->name, 'escalated_at' => now(),
        ]));
        $escalation->update(['notified_count' => $this->notify($escalation, $by)]);

        return $escalation;
    }

    /**
     * Write down the committee's decision. The first time it is written once; after that it can only be amended, with a reason, and the earlier
     * version is kept (so nothing is quietly replaced).
     */
    public function decide(int $id, string $note, ?User $by, ?string $reason = null): RiskEscalation
    {
        $escalation = RiskEscalation::findOrFail($id);
        $note = trim($note);
        if (mb_strlen($note) < self::NOTE_MIN) {
            throw ValidationException::withMessages(['decision_note' => ['Write what the committee decided, and who will own the fix.']]);
        }
        if (mb_strlen($note) > self::NOTE_MAX) {
            throw ValidationException::withMessages(['decision_note' => ['Keep the decision note under ' . self::NOTE_MAX . ' characters.']]);
        }
        $author = ['decision_note' => $note, 'decided_by' => $by?->id, 'decided_by_name' => $by?->name, 'decided_at' => now()];
        if ($escalation->isOpen()) {
            $escalation->update($author);

            return $escalation;
        }

        $reason = trim((string) $reason);
        if (mb_strlen($reason) < self::NOTE_MIN) {
            throw ValidationException::withMessages(['decision_note' => ['Say why the decision is being changed.']]);
        }
        if (mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['decision_note' => ['Keep the reason under 500 characters.']]);
        }
        if ($note === $escalation->decision_note) {
            throw ValidationException::withMessages(['decision_note' => ['The note is the same as the one on record, so there is nothing to amend.']]);
        }
        $history = $escalation->decision_history ?? [];
        $history[] = ['note' => $escalation->decision_note, 'by' => $escalation->decided_by_name, 'at' => $escalation->decided_at?->toDateTimeString(), 'reason' => $reason];
        $escalation->update($author + ['decision_history' => $history, 'amendment_reason' => $reason]);

        return $escalation;
    }

    /** Who is told: the Risk Committee, HR and the Directors, once each, and not the person who pressed the button. */
    public function recipients(?User $by): Collection
    {
        $roles = User::where('block', 0)->whereHas('roles', fn ($query) => $query->whereIn('name', ['hr_manager', 'directors']))->get();

        return $roles->merge(app(RiskCommittee::class)->users())->unique('id')->reject(fn (User $user) => $by && (int) $user->id === (int) $by->id)->values();
    }

    /** One bell each, carrying what a member needs without opening the scorecard. Returns how many were told. */
    private function notify(RiskEscalation $escalation, ?User $by): int
    {
        $todo = trim((string) (preg_split('/(?<=[.!?])\s/', trim((string) $escalation->action))[0] ?? ''), ' .');
        $message = ($escalation->escalated_by_name ?: 'Someone') . ' escalated a critical risk to the Risk Committee: ' . $escalation->metric_name . ' is ' . $escalation->figure
            . ($escalation->red_line ? ' (red line ' . $escalation->red_line . ')' : '') . '.' . ($todo !== '' ? ' To do: ' . $todo . '.' : '');
        $recipients = $this->recipients($by);

        foreach ($recipients as $user) {
            Notification::create([
                'type' => 'RiskEscalation', 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id, 'title' => 'Risk escalated to the Risk Committee',
                'message' => $message, 'action_url' => route('risk.committee', [], false) . '#escalation-' . $escalation->id,
                'data' => ['escalation_id' => $escalation->id, 'metric' => $escalation->metric_key],
            ]);
        }

        return $recipients->count();
    }
}
