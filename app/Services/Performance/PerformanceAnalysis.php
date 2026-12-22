<?php

namespace App\Services\Performance;

use App\Models\PerformanceCycle;
use App\Models\PerformanceFollowUp;
use App\Models\PerformanceMeeting;
use App\Models\PerformanceReview;
use App\Models\PerformanceSetting;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The quantitative and qualitative analysis of performance, for one employee and for the whole company.
 *
 * It is built from finalised reviews only, so it never shows a rating before HR has decided it. One employee's page is for HR, their
 * supervisor and the employee; the employee does not see who the supervisor is, the attendance and leave records or HR's analysis note, the
 * same as on the review itself. The company page is for HR and the Directors.
 */
class PerformanceAnalysis
{
    public const RECOMMENDATIONS = ['keep' => 'Keep as is', 'recognise' => 'Recognise', 'training' => 'Training and follow-up', 'improvement' => 'Improvement plan'];

    private const LEVELS_KEY = 'performance_levels';

    private const SKILLS_KEY = 'skill_areas';

    /** The lowest score of each level; anything under the last one is "Poor". HR can change the numbers on the company page. */
    public const DEFAULT_LEVELS = ['outstanding' => 9.0, 'good' => 7.0, 'meets' => 5.5, 'needs' => 4.0];

    private const LEVEL_LOOK = [
        'outstanding' => ['Outstanding', '#2e9d5b', '#fff'], 'good' => ['Good', '#7cb342', '#fff'], 'meets' => ['Meets expectations', '#f2c200', '#3b2f00'],
        'needs' => ['Needs improvement', '#f08a24', '#fff'], 'poor' => ['Poor', '#d32f2f', '#fff'],
    ];

    public const DEFAULT_SKILLS = [
        'Report writing', 'Time management', 'Customer service', 'Use of the system', 'Communication', 'Teamwork', 'Leadership', 'Knowledge of the job',
    ];

    public function __construct(private PerformanceAccess $access)
    {
    }

    // ── levels and skill areas (HR's own lists) ─────────────────────────

    /** @return array<string, array{label: string, min: float, colour: string, text: string}> best first */
    public function levels(): array
    {
        $saved = $this->setting(self::LEVELS_KEY);
        $mins = self::DEFAULT_LEVELS;
        foreach ($mins as $key => $default) {
            if (isset($saved[$key]) && is_numeric($saved[$key])) {
                $mins[$key] = (float) $saved[$key];
            }
        }
        $mins['poor'] = 0.0;
        $levels = [];
        foreach (self::LEVEL_LOOK as $key => [$label, $colour, $text]) {
            $levels[$key] = ['label' => $label, 'min' => $mins[$key], 'colour' => $colour, 'text' => $text];
        }

        return $levels;
    }

    public function levelOf(?float $score): ?array
    {
        if ($score === null) {
            return null;
        }
        foreach ($this->levels() as $key => $level) {
            if ($score >= $level['min']) {
                return ['key' => $key] + $level;
            }
        }

        return null;
    }

    public function saveLevels(array $mins): void
    {
        $values = [];
        $previous = 10.01;
        foreach (array_keys(self::DEFAULT_LEVELS) as $key) {
            $value = $mins[$key] ?? null;
            if (!is_numeric($value) || (float) $value <= 0 || (float) $value > 10) {
                throw new PerformanceException('Give every level a lowest score between 0 and 10.', 422);
            }
            if ((float) $value >= $previous) {
                throw new PerformanceException('Each level must start lower than the one above it.', 422);
            }
            $previous = $values[$key] = (float) $value;
        }
        $this->putSetting(self::LEVELS_KEY, $values);
    }

    /** @return string[] */
    public function skillAreas(): array
    {
        $saved = $this->setting(self::SKILLS_KEY);

        return $saved === [] ? self::DEFAULT_SKILLS : array_values($saved);
    }

    public function saveSkillAreas(array $lines): void
    {
        $skills = collect($lines)->map(fn ($line) => trim((string) $line))->filter()->unique(fn ($line) => mb_strtolower($line))->values()->all();
        if ($skills === [] || count($skills) > 30 || collect($skills)->contains(fn ($skill) => mb_strlen($skill) > 60)) {
            throw new PerformanceException('List between 1 and 30 skill areas, each at most 60 characters.', 422);
        }
        $this->putSetting(self::SKILLS_KEY, $skills);
    }

    /** @return string[] only the ticked skills that are on HR's list */
    public function knownSkills(array $ticked): array
    {
        return array_values(array_intersect($this->skillAreas(), array_map('strval', $ticked)));
    }

    private function setting(string $key): array
    {
        $value = PerformanceSetting::query()->where('key', $key)->value('value');
        $decoded = $value ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private function putSetting(string $key, array $value): void
    {
        PerformanceSetting::query()->updateOrCreate(['key' => $key], ['value' => json_encode($value)]);
    }

    // ── who may see and change ──────────────────────────────────────────

    /** The part this person plays on this analysis, or null when it is not for them (the committee is not given it). */
    public function roleOn(?User $user, PerformanceReview $review): ?string
    {
        $role = $this->access->role($user, $review);

        return in_array($role, [PerformanceAccess::ROLE_SUBJECT, PerformanceAccess::ROLE_HR, PerformanceAccess::ROLE_SUPERVISOR], true) ? $role : null;
    }

    // ── one employee ────────────────────────────────────────────────────

    public function employee(User $viewer, PerformanceReview $review): array
    {
        $role = $this->roleOn($viewer, $review);
        if (!$role) {
            throw new PerformanceException('You do not have access to this analysis.', 403);
        }
        if (!$review->isFinalised()) {
            throw new PerformanceException('The analysis appears once the review is finalised.', 422);
        }
        $review->loadMissing(['cycle', 'staff', 'supervisor', 'items', 'appeal', 'reviewMeeting.items']);
        $own = $role === PerformanceAccess::ROLE_SUBJECT;
        $isHr = $role === PerformanceAccess::ROLE_HR;

        $history = $this->historyOf($review);
        $previous = $history->count() > 1 ? $history->get($history->count() - 2) : null;
        $items = $review->items;
        $criteria = $items->map(fn ($item) => [
            'name' => $item->name, 'weight' => (float) $item->weight, 'self' => $item->self_rating, 'supervisor' => $item->supervisor_rating, 'hr' => $item->hr_rating,
            'gap' => $item->self_rating !== null && $item->hr_rating !== null ? $item->self_rating - $item->hr_rating : null,
            'comments' => array_filter(['Employee' => $item->self_comment, 'Supervisor' => $item->supervisor_comment, 'HR' => $item->hr_comment]),
        ])->values();
        $rated = $criteria->filter(fn ($row) => $row['hr'] !== null)->sortBy([['hr', 'desc'], ['weight', 'desc']])->values();
        $strengths = $rated->take((int) min(2, ceil($rated->count() / 2)));
        $weakest = $rated->reverse()->values()->take((int) min(2, floor($rated->count() / 2)));
        $selfScore = PerformanceScorer::score($items, 'self');
        $final = $review->final_score;

        return [
            'review' => $review,
            'role' => $role,
            'own' => $own,
            'canEdit' => !$own,
            'canAnalyse' => $isHr,
            'supervisorName' => $own ? null : $review->supervisor?->full_names,
            'score' => $final,
            'level' => $this->levelOf($final),
            'levels' => $this->levels(),
            'previousScore' => $previous?->final_score,
            'change' => $previous && $previous->final_score !== null && $final !== null ? round($final - $previous->final_score, 2) : null,
            'selfScore' => $selfScore,
            'supervisorScore' => PerformanceScorer::score($items, 'supervisor'),
            'criteria' => $criteria,
            // The figures kept with the review when it was finalised
            'records' => $own ? [] : array_values(array_filter((array) ($review->metrics['items'] ?? []), fn ($item) => is_array($item) && isset($item['label']))),
            'trend' => $history->map(fn (PerformanceReview $past) => ['cycle' => $past->cycle?->name, 'score' => $past->final_score, 'level' => $this->levelOf($past->final_score)])->values(),
            'strengths' => $strengths,
            'weakest' => $weakest,
            'summaries' => array_filter(['Employee' => $review->self_summary, 'Supervisor' => $review->supervisor_summary, 'HR' => $review->final_comment]),
            'meeting' => $this->meetingNotes($review),
            'skills' => $this->skillsOf($review),
            'skillAreas' => $this->skillAreas(),
            'training' => $this->followUps($review, PerformanceFollowUp::TRAINING),
            'goals' => $this->followUps($review, PerformanceFollowUp::GOAL),
            'lastGoals' => $previous ? $this->followUps($previous, PerformanceFollowUp::GOAL) : collect(),
            'lastReview' => $previous,
            'appeal' => $review->appeal && $review->appeal->isDecided() ? $review->appeal : null,
            'hrAnalysis' => $own || !$isHr ? null : $review->hr_analysis,
            'recommendation' => $own || !$isHr ? null : $review->recommendation,
        ];
    }

    /** The finalised reviews of the same person up to this one, oldest first (the last six). */
    private function historyOf(PerformanceReview $review): Collection
    {
        return PerformanceReview::with('cycle')->where('staff_id', $review->staff_id)->where('status', PerformanceReview::STATUS_FINALISED)->get()
            ->filter(fn (PerformanceReview $past) => $past->id === $review->id || ($past->cycle && $past->cycle->period_end < $review->cycle->period_end))
            ->sortBy(fn (PerformanceReview $past) => $past->cycle?->period_end)->values()->take(-6)->values();
    }

    /** @return array{feedback: ?string, skill_gaps: ?string, extras: array<int, array{title: string, notes: string}>} */
    private function meetingNotes(PerformanceReview $review): array
    {
        $items = $review->reviewMeeting?->items ?? collect();

        return [
            'feedback' => $items->firstWhere('section', 'performance_feedback')?->notes,
            'skill_gaps' => $items->firstWhere('section', 'skill_gaps')?->notes,
            'extras' => $items->where('section', PerformanceMeeting::OTHER)->map(fn ($item) => ['title' => $item->title, 'notes' => $item->notes])->values()->all(),
        ];
    }

    /** @return string[] */
    public function skillsOf(PerformanceReview $review): array
    {
        $skills = $review->skill_areas ? json_decode($review->skill_areas, true) : [];

        return is_array($skills) ? $skills : [];
    }

    /** The goals or training needs written at a review's meeting, one per line, with what has been recorded about each. */
    public function followUps(PerformanceReview $review, string $kind): Collection
    {
        $section = $kind === PerformanceFollowUp::GOAL ? 'goals' : 'training_needs';
        $review->loadMissing('reviewMeeting.items');
        $item = $review->reviewMeeting?->items->firstWhere('section', $section);
        if (!$item) {
            return collect();
        }
        $recorded = PerformanceFollowUp::where('review_id', $review->id)->where('kind', $kind)->get()->keyBy('item_hash');

        return collect(preg_split('/\r\n|\r|\n/', (string) $item->notes))
            ->map(fn ($line) => trim((string) preg_replace('/^\s*(?:[-*•]+|\d+[.)])\s*/u', '', $line)))
            ->filter()->unique()
            ->map(function (string $line) use ($recorded, $kind, $review, $item) {
                $hash = sha1(mb_strtolower($line));
                $status = $recorded->get($hash)?->status;

                return ['review_id' => $review->id, 'hash' => $hash, 'text' => $line, 'status' => $status, 'label' => $status ? PerformanceFollowUp::STATUSES[$kind][$status] ?? $status : null,
                    'approved' => (bool) $item->approved];
            })->values();
    }

    /**
     * Record what happened to a goal or a training need. It must be one from this review's meeting or, for last cycle's goals, from the
     * same person's previous finalised review.
     */
    public function setFollowUp(User $actor, PerformanceReview $review, int $ownerId, string $kind, string $hash, string $status): void
    {
        $this->mayEdit($actor, $review);
        if (!isset(PerformanceFollowUp::STATUSES[$kind][$status])) {
            throw new PerformanceException('Choose one of the statuses on the list.', 422);
        }
        $history = $this->historyOf($review->loadMissing('cycle'));
        $owner = $history->firstWhere('id', $ownerId);
        $line = $owner ? $this->followUps($owner, $kind)->firstWhere('hash', $hash) : null;
        if (!$line) {
            throw new PerformanceException('That goal or training need is not on this review.', 422);
        }
        PerformanceFollowUp::updateOrCreate(['review_id' => $owner->id, 'kind' => $kind, 'item_hash' => $hash], ['text' => $line['text'], 'status' => $status, 'updated_by' => $actor->id]);
    }

    public function setSkills(User $actor, PerformanceReview $review, array $ticked): void
    {
        $this->mayEdit($actor, $review);
        $review->forceFill(['skill_areas' => json_encode($this->knownSkills($ticked))])->save();
    }

    public function setHrAnalysis(User $actor, PerformanceReview $review, ?string $analysis, ?string $recommendation): void
    {
        if ($this->roleOn($actor, $review) !== PerformanceAccess::ROLE_HR) {
            throw new PerformanceException('Only HR writes the analysis.', 403);
        }
        if (!$review->isFinalised()) {
            throw new PerformanceException('The analysis is written once the review is finalised.', 422);
        }
        if ($recommendation !== null && $recommendation !== '' && !isset(self::RECOMMENDATIONS[$recommendation])) {
            throw new PerformanceException('Choose one of the recommendations on the list.', 422);
        }
        $analysis = trim((string) $analysis);
        if (mb_strlen($analysis) > 4000) {
            throw new PerformanceException('The analysis can be at most 4000 characters.', 422);
        }
        $review->forceFill(['hr_analysis' => $analysis !== '' ? $analysis : null, 'recommendation' => $recommendation ?: null, 'analysed_by' => $actor->id, 'analysed_at' => now()])->save();
    }

    private function mayEdit(User $actor, PerformanceReview $review): void
    {
        if (!in_array($this->roleOn($actor, $review), [PerformanceAccess::ROLE_HR, PerformanceAccess::ROLE_SUPERVISOR], true)) {
            throw new PerformanceException('Only HR or the supervisor can record this.', 403);
        }
        if (!$review->isFinalised()) {
            throw new PerformanceException('This is recorded once the review is finalised.', 422);
        }
    }

    // ── the whole company ───────────────────────────────────────────────

    /** Cycles that have reviews, newest first. */
    public function cycles(): Collection
    {
        return PerformanceCycle::where('status', '!=', PerformanceCycle::STATUS_DRAFT)->orderByDesc('period_end')->orderByDesc('id')->get();
    }

    public function departments(): Collection
    {
        return DB::table('sys_set_departments')->orderBy('department_name')->pluck('department_name', 'id');
    }

    public function company(PerformanceCycle $cycle, ?int $departmentId = null): array
    {
        $departments = $this->departments();
        $all = $this->reviewsOf($cycle, $departmentId);
        $final = $all->filter->isFinalised()->values();
        $earlier = $this->cycles()->filter(fn (PerformanceCycle $other) => $other->period_end < $cycle->period_end)->values();
        $before = $earlier->first() ? $this->reviewsOf($earlier->first(), $departmentId)->filter->isFinalised() : collect();
        $levels = $this->levels();

        $distribution = [];
        foreach ($levels as $key => $level) {
            $count = $final->filter(fn (PerformanceReview $review) => ($this->levelOf($review->final_score)['key'] ?? null) === $key)->count();
            $distribution[$key] = $level + ['count' => $count, 'share' => $final->count() ? $count / $final->count() : 0];
        }
        $appealed = $all->filter(fn (PerformanceReview $review) => $review->appeal !== null);
        $deadlinePassed = $cycle->deadline && $cycle->deadline->lt(today());

        $byDepartment = $all->groupBy(fn (PerformanceReview $review) => (int) ($review->staff?->department_id ?? 0))->map(function (Collection $group, int $id) use ($departments, $before) {
            $done = $group->filter->isFinalised();
            $average = $this->average($done);
            $past = $this->average($before->filter(fn (PerformanceReview $review) => (int) ($review->staff?->department_id ?? 0) === $id));

            return [
                'name' => $departments[$id] ?? 'No department', 'reviewed' => $done->count(), 'total' => $group->count(), 'average' => $average,
                'change' => $average !== null && $past !== null ? round($average - $past, 2) : null, 'selfGap' => $this->selfGap($done),
                'topSkill' => $this->skillCounts($done)->keys()->first(),
            ];
        })->sortBy('name')->values();

        $criteria = $final->flatMap(fn (PerformanceReview $review) => $review->items)->filter(fn ($item) => $item->hr_rating !== null)
            ->groupBy('name')->map(fn (Collection $items, $name) => ['name' => $name, 'average' => round($items->avg('hr_rating'), 1), 'staff' => $items->count()])
            ->sortBy('average')->values()->take(6);

        $trend = $earlier->take(5)->reverse()->push($cycle)->map(fn (PerformanceCycle $past) => [
            'cycle' => $past->name, 'average' => $past->id === $cycle->id ? $this->average($final) : $this->average($this->reviewsOf($past, $departmentId)->filter->isFinalised()),
        ])->filter(fn ($row) => $row['average'] !== null)->values();

        $training = $final->flatMap(fn (PerformanceReview $review) => $this->followUps($review, PerformanceFollowUp::TRAINING));
        $lastGoals = $final->flatMap(function (PerformanceReview $review) {
            $history = $this->historyOf($review);

            return $history->count() > 1 ? $this->followUps($history->get($history->count() - 2), PerformanceFollowUp::GOAL) : collect();
        });
        $goalShare = fn (string $status) => $lastGoals->whereNotNull('status')->count() ? (int) round($lastGoals->where('status', $status)->count() / $lastGoals->whereNotNull('status')->count() * 100) : null;

        return [
            'cycle' => $cycle,
            'previousCycle' => $earlier->first(),
            'departmentId' => $departmentId,
            'total' => $all->count(),
            'finalised' => $final->count(),
            'open' => $all->count() - $final->count(),
            'pastDeadline' => $deadlinePassed ? $all->count() - $final->count() : 0,
            'average' => $this->average($final),
            'previousAverage' => $this->average($before),
            'goodOrBetter' => $distribution['outstanding']['count'] + $distribution['good']['count'],
            'needsOrPoor' => $distribution['needs']['count'] + $distribution['poor']['count'],
            'appeals' => $appealed->count(),
            'appealsChanged' => $appealed->filter(fn (PerformanceReview $review) => in_array($review->appeal->outcome, ['upheld', 'partly_upheld'], true))->count(),
            'distribution' => $distribution,
            'byDepartment' => $byDepartment,
            'weakestCriteria' => $criteria,
            'trend' => $trend,
            'skills' => $this->skillCounts($final),
            'training' => ['approved' => $training->where('approved', true)->count(), 'total' => $training->count(), 'done' => $training->where('status', 'done')->count()],
            'goals' => ['set' => $lastGoals->count(), 'assessed' => $lastGoals->whereNotNull('status')->count(), 'met' => $goalShare('met'), 'partly' => $goalShare('partly'), 'not_met' => $goalShare('not_met')],
        ];
    }

    public function setManagementAnalysis(User $actor, PerformanceCycle $cycle, ?string $analysis): void
    {
        if (!$this->access->isHr($actor)) {
            throw new PerformanceException('Only HR writes the analysis.', 403);
        }
        $analysis = trim((string) $analysis);
        if (mb_strlen($analysis) > 8000) {
            throw new PerformanceException('The analysis can be at most 8000 characters.', 422);
        }
        $cycle->forceFill(['management_analysis' => $analysis !== '' ? $analysis : null, 'management_analysis_by' => $actor->id, 'management_analysis_at' => now()])->save();
    }

    private function reviewsOf(PerformanceCycle $cycle, ?int $departmentId): Collection
    {
        return PerformanceReview::with(['staff', 'items', 'appeal', 'cycle', 'reviewMeeting.items'])->where('cycle_id', $cycle->id)->get()
            ->filter(fn (PerformanceReview $review) => $departmentId === null || (int) ($review->staff?->department_id ?? 0) === $departmentId)->values();
    }

    private function average(Collection $reviews): ?float
    {
        $scores = $reviews->pluck('final_score')->filter(fn ($score) => $score !== null);

        return $scores->isEmpty() ? null : round($scores->avg(), 2);
    }

    /** How far above the final score people rate themselves, on average. */
    private function selfGap(Collection $reviews): ?float
    {
        $gaps = $reviews->map(function (PerformanceReview $review) {
            $self = PerformanceScorer::score($review->items, 'self');

            return $self !== null && $review->final_score !== null ? $self - $review->final_score : null;
        })->filter(fn ($gap) => $gap !== null);

        return $gaps->isEmpty() ? null : round($gaps->avg(), 2);
    }

    /** @return Collection<string, int> skill area => number of staff, most common first */
    private function skillCounts(Collection $reviews): Collection
    {
        return $reviews->flatMap(fn (PerformanceReview $review) => $this->skillsOf($review))->countBy()->sortDesc();
    }
}
