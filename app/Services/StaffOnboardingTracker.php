<?php

namespace App\Services;

use App\Models\Contract;
use App\Models\Staff;
use App\Models\StaffDraft;
use App\Models\StaffOnboardingInvitation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;

/**
 * One list of everyone being onboarded, whichever way it started: an invitation sent for the employee to fill in, or HR adding
 * the staff member directly on Add Staff (kept as a draft until saved). Each row says how far it has got, stage by stage, and
 * what to do next.
 *
 * The stages are the tabs of Add Staff, in order, and then the contract, which is added after Save Staff. A person who has been
 * saved as staff but has no contract yet is still in progress, waiting at "Add contract".
 */
class StaffOnboardingTracker
{
    public const GROUP_IN_PROGRESS = 'in_progress';
    public const GROUP_FINISHED = 'finished';
    public const GROUP_CLOSED = 'closed';

    public const CONTRACT = 'contract';

    /** The tabs that the employee fills in on the invitation form; HR does the rest on Add Staff. */
    private const EMPLOYEE_STAGES = ['personal', 'contact', 'banking', 'documents'];

    /** A queued invitation that has still not gone out after this long is stuck (most often the queue worker is not running). */
    private const STUCK_AFTER_MINUTES = 15;

    private const INVITATION_LABELS = [
        'sending' => 'Sending the email',
        'sent' => 'Link sent',
        'submitted' => 'Awaiting review',
        'reviewed' => 'Approved, staff record not yet created',
        'approved' => 'Staff created',
        'revoked' => 'Cancelled',
        'mail_failed' => 'Email failed',
    ];

    public const SOURCE_INVITATION = 'Invitation';
    public const SOURCE_HR = 'Added by HR';

    /** What the "Started as" filter offers: the value in the address => the source a row carries. */
    public const SOURCES = ['invitation' => self::SOURCE_INVITATION, 'hr' => self::SOURCE_HR];

    /** Every status a row can have: key => [short label, colour]. The long wording stays in a row's status_label. */
    public const STATUSES = [
        'sending' => ['Sending', 'info'],
        'not_sent' => ['Not sent yet', 'danger'],
        'link_sent' => ['Link sent', 'info'],
        'link_expired' => ['Link expired', 'warning'],
        'awaiting_review' => ['Awaiting review', 'primary'],
        'approved' => ['Approved', 'primary'],
        'draft' => ['Draft', 'secondary'],
        'no_contract' => ['No contract yet', 'warning'],
        'created' => ['Staff created', 'success'],
        'cancelled' => ['Cancelled', 'secondary'],
        'mail_failed' => ['Email failed', 'danger'],
    ];

    /** The statuses that can occur in each group, in the order the filter lists them. */
    private const GROUP_STATUSES = [
        self::GROUP_IN_PROGRESS => ['sending', 'not_sent', 'link_sent', 'link_expired', 'awaiting_review', 'approved', 'draft', 'no_contract'],
        self::GROUP_FINISHED => ['created'],
        self::GROUP_CLOSED => ['cancelled', 'mail_failed'],
    ];

    /** @return array<string, string> stage key => what people read, in order */
    public static function stageLabels(): array
    {
        return StaffDraft::STAGES + [self::CONTRACT => 'Add contract'];
    }

    /**
     * Every onboarding as a row, newest rules applied per group by the caller.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(): Collection
    {
        // The encrypted form contents are never read here: the list needs only who, when and how far
        $invitations = StaffOnboardingInvitation::query()
            ->select(['id', 'recipient_email', 'status', 'invited_by', 'staff_id', 'expires_at', 'submitted_at', 'reviewed_at', 'created_at'])
            ->latest()
            ->get();
        $drafts = StaffDraft::query()
            ->select(['id', 'created_by', 'title', 'last_tab', 'stages', 'onboarding_invitation_id', 'employment_type', 'staff_number', 'staff_id', 'completed_at', 'created_at', 'updated_at'])
            ->get();

        $byInvitation = $drafts->whereNotNull('onboarding_invitation_id')->groupBy('onboarding_invitation_id')
            ->map(fn (Collection $group) => $group->sortBy(fn (StaffDraft $draft) => [$draft->completed_at === null ? 0 : 1, -$draft->id])->first());
        $invitationIds = $invitations->pluck('id')->all();

        $staffIds = $invitations->pluck('staff_id')->merge($drafts->pluck('staff_id'))->filter()->unique()->values()->all();
        $staff = $staffIds ? Staff::whereIn('id', $staffIds)->get(['id', 'full_names', 'staff_number', 'position_id'])->keyBy('id') : collect();
        $withContract = $staffIds ? Contract::whereIn('staff_id', $staffIds)->pluck('staff_id')->flip() : collect();
        $people = $this->people($invitations->pluck('invited_by')->merge($drafts->pluck('created_by'))->filter()->unique()->values()->all());

        $rows = collect();

        foreach ($invitations as $invitation) {
            $rows->push($this->invitationRow($invitation, $byInvitation->get($invitation->id), $staff, $withContract, $people));
        }

        // Drafts and finished records of staff added directly (an invitation's own are part of its row)
        foreach ($drafts as $draft) {
            if ($draft->onboarding_invitation_id !== null && in_array((int) $draft->onboarding_invitation_id, $invitationIds, true)) {
                continue;
            }
            $rows->push($this->draftRow($draft, $staff, $withContract, $people));
        }

        return $rows->values();
    }

    /** The rows of one group, in the order that suits it: what has been open longest first, the rest newest first. */
    public static function inGroup(Collection $rows, string $group): Collection
    {
        $rows = $rows->where('group', $group);

        return ($group === self::GROUP_IN_PROGRESS ? $rows->sortBy(fn ($row) => $row['started_at']->timestamp) : $rows->sortByDesc(fn ($row) => $row['started_at']->timestamp))->values();
    }

    /** @return array<string, array{0: string, 1: string}> the statuses worth filtering by in a group: key => [label, colour] */
    public static function statusOptions(string $group): array
    {
        $options = [];
        foreach (self::GROUP_STATUSES[$group] ?? [] as $key) {
            $options[$key] = self::STATUSES[$key];
        }

        return $options;
    }

    /**
     * Narrow rows by what was typed and by how they started. The search looks at the name, the email, the staff number and who
     * started it, and ignores capital letters.
     *
     * @param string|null $source a key of SOURCES
     */
    public static function filter(Collection $rows, ?string $search, ?string $source = null): Collection
    {
        $needle = mb_strtolower(trim((string) $search));
        $wanted = self::SOURCES[$source] ?? null;

        return $rows->filter(function (array $row) use ($needle, $wanted) {
            if ($wanted !== null && $row['source'] !== $wanted) {
                return false;
            }
            if ($needle === '') {
                return true;
            }
            foreach ([$row['name'] ?? null, $row['email'] ?? null, $row['staff_number'] ?? null, $row['started_by'] ?? null] as $field) {
                if ($field !== null && str_contains(mb_strtolower((string) $field), $needle)) {
                    return true;
                }
            }

            return false;
        })->values();
    }

    /** @return array<string, int> how many rows have each status */
    public static function statusCounts(Collection $rows): array
    {
        return $rows->countBy('status_key')->all();
    }

    /** @return array<string, int> */
    public static function counts(Collection $rows): array
    {
        return [
            self::GROUP_IN_PROGRESS => $rows->where('group', self::GROUP_IN_PROGRESS)->count(),
            self::GROUP_FINISHED => $rows->where('group', self::GROUP_FINISHED)->count(),
            self::GROUP_CLOSED => $rows->where('group', self::GROUP_CLOSED)->count(),
        ];
    }

    /** @param Collection<int, Staff> $staff @param Collection<int, int> $withContract @param array<int, string> $people */
    private function invitationRow(StaffOnboardingInvitation $invitation, ?StaffDraft $draft, Collection $staff, Collection $withContract, array $people): array
    {
        $status = (string) $invitation->status;
        $person = $invitation->staff_id ? $staff->get($invitation->staff_id) : null;
        $staffSaved = $status === 'approved';

        if (in_array($status, ['revoked', 'mail_failed'], true)) {
            $group = self::GROUP_CLOSED;
        } elseif (in_array($status, ['sending', 'sent', 'submitted', 'reviewed'], true)) {
            $group = self::GROUP_IN_PROGRESS;
        } else {
            $group = self::GROUP_FINISHED; // approved, and the older 'completed' invitations
        }

        // How far each Add Staff stage has got: HR's own walk through the form once a draft exists, otherwise what the status implies
        if ($status === 'approved') {
            $statuses = $draft && $draft->completed_at !== null ? $draft->stageStatuses() : StaffDraft::finishedStages(false);
        } elseif ($draft && $draft->completed_at === null) {
            $statuses = $draft->stageStatuses();
        } else {
            $statuses = [];
            foreach (array_keys(StaffDraft::STAGES) as $key) {
                $statuses[$key] = in_array($status, ['submitted', 'reviewed'], true) && in_array($key, self::EMPLOYEE_STAGES, true) ? 'complete' : 'pending';
            }
        }

        $hasContract = $person && $withContract->has($person->id);
        $stages = $this->stages($statuses, $staffSaved, $hasContract);

        // Saved as staff but still no contract: onboarding is not over, it is waiting at "Add contract"
        if ($status === 'approved' && $person && !$hasContract) {
            $group = self::GROUP_IN_PROGRESS;
        }

        $label = self::INVITATION_LABELS[$status] ?? ucfirst(str_replace('_', ' ', $status));
        if ($status === 'sent' && $invitation->expires_at && $invitation->expires_at->isPast()) {
            $label = 'Link expired';
        }
        $stuck = $status === 'sending' && $invitation->created_at && $invitation->created_at->diffInMinutes(now(), true) >= self::STUCK_AFTER_MINUTES;
        if ($stuck) {
            $label = 'Email not sent yet, it is still waiting to go out';
        }
        if ($status === 'approved' && $group === self::GROUP_IN_PROGRESS) {
            $label = 'Staff created, no contract yet';
        }

        $row = $this->base('invitation-' . $invitation->id, self::SOURCE_INVITATION, $invitation->created_at, $stages);
        $row['name'] = ($draft?->title) ?: ($person?->full_names) ?: $invitation->recipient_email;
        $row['email'] = $invitation->recipient_email;
        $row['started_by'] = $people[$invitation->invited_by] ?? null;
        $row['status_label'] = $label;
        $row['status_key'] = match (true) {
            $status === 'mail_failed' => 'mail_failed',
            $status === 'revoked' => 'cancelled',
            $stuck => 'not_sent',
            $status === 'sending' => 'sending',
            $status === 'sent' && $invitation->expires_at && $invitation->expires_at->isPast() => 'link_expired',
            $status === 'sent' => 'link_sent',
            $status === 'submitted' => 'awaiting_review',
            $status === 'reviewed' => 'approved',
            $status === 'approved' && $group === self::GROUP_IN_PROGRESS => 'no_contract',
            default => 'created',
        };
        $row['staff_number'] = $person?->staff_number ?: $draft?->staff_number;
        $row['expires_at'] = in_array($status, ['sent', 'submitted'], true) ? $invitation->expires_at : null;
        $row['finished_at'] = $group === self::GROUP_FINISHED ? ($draft?->completed_at ?: $invitation->reviewed_at ?: $invitation->created_at) : null;
        $row['group'] = $group;
        $row['now_at'] = match (true) {
            $stuck => 'The email has not gone out. Ask IT to check that the queue worker is running, or cancel and send it again',
            $status === 'sending' => 'The email is being sent',
            $status === 'sent' => 'Waiting for the employee to fill in the form',
            $status === 'submitted' => 'Waiting for HR to review what was submitted',
            $group === self::GROUP_CLOSED => '—',
            default => $this->nowAt($stages),
        };

        $row['actions'] = $this->invitationActions($invitation, $draft, $status, $person, $hasContract);

        return $row;
    }

    /** @param Collection<int, Staff> $staff @param Collection<int, int> $withContract @param array<int, string> $people */
    private function draftRow(StaffDraft $draft, Collection $staff, Collection $withContract, array $people): array
    {
        $finished = $draft->completed_at !== null;
        $person = $draft->staff_id ? $staff->get($draft->staff_id) : null;
        $hasContract = $person && $withContract->has($person->id);
        $statuses = $draft->stageStatuses();
        $stages = $this->stages($statuses, $finished, $hasContract);

        $row = $this->base('draft-' . $draft->id, self::SOURCE_HR, $draft->created_at, $stages);
        $row['name'] = $draft->title ?: ($person?->full_names) ?: 'Untitled (nothing typed yet)';
        $row['email'] = null;
        $row['started_by'] = $people[$draft->created_by] ?? null;
        $row['staff_number'] = $person?->staff_number ?: $draft->staff_number;
        $row['expires_at'] = null;
        $row['finished_at'] = $finished && $hasContract ? $draft->completed_at : null;
        $row['group'] = $finished && $hasContract ? self::GROUP_FINISHED : self::GROUP_IN_PROGRESS;
        $row['status_label'] = !$finished ? 'Draft' : ($hasContract ? 'Staff created' : 'Staff created, no contract yet');
        $row['status_key'] = !$finished ? 'draft' : ($hasContract ? 'created' : 'no_contract');
        $row['now_at'] = $this->nowAt($stages);
        $row['actions'] = [];

        if (!$finished) {
            $row['actions'][] = ['label' => 'Resume', 'url' => route('staff.create', ['draft' => $draft->id]), 'method' => 'get', 'style' => 'primary'];
            $row['actions'][] = ['label' => 'Discard', 'url' => route('staff.drafts.destroy', $draft->id), 'method' => 'delete', 'style' => 'outline-danger', 'confirm' => 'Discard this draft? What was saved in it, including its files, is deleted, and its staff number goes back.'];
        } elseif ($person) {
            $row['actions'] = $this->afterSaving($person, $hasContract);
        }

        return $row;
    }

    /** The fields every row has. @param \Carbon\CarbonInterface|null $startedAt @param array<int, array<string, string>> $stages */
    private function base(string $key, string $source, $startedAt, array $stages): array
    {
        return [
            'key' => $key,
            'source' => $source,
            'started_at' => $startedAt ?: now(),
            'days_open' => max(0, (int) floor(($startedAt ?: now())->diffInDays(now(), true))),
            'stages' => $stages,
        ];
    }

    /**
     * The stages of a row as a list for display: each Add Staff tab (the System User tab left out when it does not apply),
     * then the contract.
     *
     * @param array<string, string> $statuses
     * @return array<int, array{key: string, label: string, status: string}>
     */
    private function stages(array $statuses, bool $staffSaved, bool $hasContract): array
    {
        $list = [];
        foreach (StaffDraft::STAGES as $key => $label) {
            $status = $statuses[$key] ?? 'pending';
            if ($status === 'skipped') {
                continue;
            }
            $list[] = ['key' => $key, 'label' => $label, 'status' => $status];
        }
        $list[] = ['key' => self::CONTRACT, 'label' => 'Add contract', 'status' => $staffSaved && $hasContract ? 'complete' : 'pending'];

        return $list;
    }

    /** The first stage that is not done: what the person is waiting at. @param array<int, array{key: string, label: string, status: string}> $stages */
    private function nowAt(array $stages): string
    {
        foreach ($stages as $stage) {
            if ($stage['status'] !== 'complete') {
                return $stage['label'];
            }
        }

        return 'All done';
    }

    private function invitationActions(StaffOnboardingInvitation $invitation, ?StaffDraft $draft, string $status, ?Staff $person, bool $hasContract): array
    {
        $actions = [];

        if ($status === 'submitted') {
            $actions[] = ['label' => 'Review submission', 'url' => route('staff.onboarding.review', $invitation), 'method' => 'get', 'style' => 'outline-primary'];
        } elseif ($status === 'reviewed') {
            $actions[] = $draft && $draft->completed_at === null
                ? ['label' => 'Resume draft', 'url' => route('staff.create', ['draft' => $draft->id]), 'method' => 'get', 'style' => 'primary']
                : ['label' => 'Continue to Add Staff', 'url' => route('staff.create', ['onboarding' => $invitation->id]), 'method' => 'get', 'style' => 'primary'];
        } elseif ($status === 'approved' && $person) {
            $actions = $this->afterSaving($person, $hasContract);
        }

        if (in_array($status, ['sending', 'sent', 'submitted', 'reviewed'], true)) {
            $actions[] = [
                'label' => in_array($status, ['sending', 'sent'], true) ? 'Revoke' : 'Reject', 'url' => route('staff.onboarding.revoke', $invitation), 'method' => 'delete', 'style' => 'outline-danger',
                'confirm' => 'Cancel this onboarding? Any submitted details and files will be deleted.',
            ];
        }

        return $actions;
    }

    /** What to do for someone already saved as staff: add the contract, or look at them. @return array<int, array<string, string>> */
    private function afterSaving(Staff $person, bool $hasContract): array
    {
        if (!$hasContract) {
            return [['label' => 'Add contract', 'url' => route('contract.create', ['staff_id' => $person->id, 'position_id' => $person->position_id]), 'method' => 'get', 'style' => 'primary']];
        }

        return [['label' => 'View staff', 'url' => route('staff.show', Crypt::encrypt($person->id)), 'method' => 'get', 'style' => 'outline-primary']];
    }

    /** @param array<int, int> $ids @return array<int, string> user id => name */
    private function people(array $ids): array
    {
        if (!$ids) {
            return [];
        }

        try {
            return User::whereIn('id', $ids)->pluck('name', 'id')->all();
        } catch (\Throwable) {
            return [];
        }
    }
}
