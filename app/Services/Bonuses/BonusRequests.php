<?php

namespace App\Services\Bonuses;

use App\Models\BonusRequest;
use App\Models\BonusRequestEvent;
use App\Models\BonusSetting;
use App\Models\BonusWay;
use App\Models\EmployeeContract;
use App\Models\PayrollElement;
use App\Models\PayrollPeriod;
use App\Models\PayrollPeriodItem;
use App\Models\PayrollSummary;
use App\Models\PerformanceAppeal;
use App\Models\PerformanceReview;
use App\Models\Staff;
use App\Models\User;
use App\Services\Gratuity\Gratuity;
use App\Services\Performance\PerformanceAnalysis;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bonus requests: the rules, and every step a request goes through.
 *
 * HR (or the Directors) asks for a bonus for one staff member and one payroll month. A second person approves it. On approval the amount is
 * added to that month's one-time items, so payroll pays it, and taxes it, with the salary. Nobody approves a bonus for themselves, and the
 * person who asked for a bonus cannot approve it. The amount is a fixed figure, a share of basic pay, the share HR has set for the level of a
 * finalised performance review, or the gratuity/service pay owed on a contract that has such terms (what is earned less what was already asked for
 * or paid), or any other way HR has added on the Settings tab (see BonusWay): a set amount, a set share of basic pay, or a set number of days.
 */
class BonusRequests
{
    private const MIN_TEXT = 5;

    private const MAX_AMOUNT = 99999999;

    /** The share of basic pay one bonus can be asked for at most, whatever the cap is set to. */
    private const MAX_PERCENT = 500;

    public function __construct(private BonusNotifications $notifications, private Gratuity $gratuity)
    {
    }

    /* ---------------------------------------------------------------- the rules */

    /** Whether payroll has been processed for the month, so nothing can be added to it any more (as on the Monthly Items page). */
    public function periodLocked(PayrollPeriod $period): bool
    {
        return PayrollSummary::where('period_id', $period->id)->exists();
    }

    /** The calendar months a bonus can still be added to: open on the calendar and not yet processed, earliest first. */
    public function openPeriods(): Collection
    {
        $periods = PayrollPeriod::where('current_status_id', 5)->orderByDesc('start_date')->limit(24)->get();
        $processed = PayrollSummary::whereIn('period_id', $periods->pluck('id'))->distinct()->pluck('period_id')->all();

        return $periods->reject(fn (PayrollPeriod $period) => in_array($period->id, $processed, true))->sortBy('start_date')->values();
    }

    /** The contracts a staff member earns gratuity on, with what is owed on each, for the form to choose from. */
    public function gratuityContracts(int $staffId, ?BonusRequest $except = null): Collection
    {
        return $this->gratuity->forStaff($staffId, CarbonImmutable::today(), $except?->id)->map(fn (array $row) => [
            'id' => $row['contract']->id,
            'label' => $row['earned']['from']->format('d M Y') . ' to ' . $row['earned']['to']->format('d M Y') . ' (' . $row['earned']['terms'] . ')',
            'earned' => $row['earned']['amount'],
            'requested' => $row['requested'],
            'owed' => $row['owed'],
            'usable' => $row['owed'] > 0,
        ])->values();
    }

    /** The one-time earnings a bonus can be paid as. */
    public function earnings(): Collection
    {
        return PayrollElement::approved()->orderBy('element_name')->get()
            ->filter(fn (PayrollElement $element) => $element->canBeOneTimeItem() && (string) $element->element_type === '2')->values();
    }

    /** The contract a staff member is paid on in the month (the latest when there are several), or null. */
    public function contractFor(int $staffId, PayrollPeriod $period): ?EmployeeContract
    {
        return EmployeeContract::active()
            ->coveringPeriod($period->start_date->toDateString(), $period->end_date->toDateString())
            ->where('staff_id', $staffId)->get()
            ->sortByDesc(fn (EmployeeContract $contract) => [(string) $contract->date_start?->toDateString(), $contract->id])->first();
    }

    /**
     * A staff member's finalised performance reviews and whether a bonus can be based on each.
     *
     * @return Collection<int, array{review: PerformanceReview, label: string, score: ?float, level: ?array, percent: ?float, usable: bool, why: ?string}>
     */
    public function reviewsFor(int $staffId, ?BonusRequest $except = null): Collection
    {
        $analysis = app(PerformanceAnalysis::class);

        return PerformanceReview::with(['cycle', 'appeal'])->where('staff_id', $staffId)->where('status', PerformanceReview::STATUS_FINALISED)
            ->orderByDesc('finalised_at')->orderByDesc('id')->get()
            ->map(function (PerformanceReview $review) use ($analysis, $except) {
                $score = $review->final_score;
                $level = $score !== null ? $analysis->levelOf((float) $score) : null;
                $percent = $level ? BonusSetting::levelPercent($level['key']) : null;
                $why = null;
                if ($score === null) {
                    $why = 'This review has no final score.';
                } elseif ($review->appeal && $review->appeal->status === PerformanceAppeal::STATUS_FILED) {
                    $why = 'An appeal against this review has not been decided yet.';
                } elseif (BonusRequest::query()->where('review_id', $review->id)->whereIn('status', BonusRequest::ACTIVE)
                    ->when($except, fn ($query) => $query->where('id', '!=', $except->id))->exists()) {
                    $why = 'A bonus has already been asked for on this review.';
                } elseif ($percent === null) {
                    $why = 'No bonus share is set for ' . $level['label'] . '. Set it on the Settings tab.';
                }

                return [
                    'review' => $review,
                    'label' => ($review->cycle?->name ?? 'Review') . ($level ? ' - ' . $level['label'] : '') . ($score !== null ? ' (' . number_format((float) $score, 2) . ')' : ''),
                    'score' => $score !== null ? (float) $score : null,
                    'level' => $level,
                    'percent' => $percent,
                    'usable' => $why === null,
                    'why' => $why,
                ];
            })->values();
    }

    /**
     * What a bonus would be, and what is wrong with it. $data: element_id, basis (the key of a way), amount, percent, review_id, contract_id.
     * With $strict false, a field not filled in yet is not a problem (the form asks while it is being filled in); the amount is then null.
     * $existing is the request being looked at again, so it is not counted twice.
     *
     * @return array{problems: string[], amount: ?float, basic: ?float, percent: ?float, level_key: ?string, review_id: ?int, contract_id: ?int, note: ?string, element: ?PayrollElement, method: ?string}
     */
    public function quote(Staff $staff, ?PayrollPeriod $period, array $data, bool $strict = true, ?BonusRequest $existing = null): array
    {
        $problems = [];
        $basic = null;
        $month = $period?->start_date?->format('F Y');

        if ((int) $staff->current_status_id !== 1) {
            $problems[] = 'Only current staff can be given a bonus.';
        }

        if (!$period) {
            if ($strict) {
                $problems[] = 'Choose the pay month.';
            }
        } else {
            $problems = array_merge($problems, $this->periodProblems($staff, $period, $month, $basic));
        }

        $element = !empty($data['element_id']) ? PayrollElement::find((int) $data['element_id']) : null;
        if (!$element) {
            if ($strict) {
                $problems[] = 'Choose what the bonus is paid as.';
            }
        } elseif (!$this->earnings()->contains('id', $element->id)) {
            $problems[] = "{$element->element_name} cannot be used for a bonus. Choose a one-time earning (set under Payroll Elements).";
        }

        $basis = (string) ($data['basis'] ?? BonusRequest::BASIS_FIXED);
        $way = BonusWay::forKey($basis);
        $method = $way?->method;
        if ($way && !$way->active && !$existing) {
            $problems[] = "\"{$way->label}\" is not in use any more. Choose another way to set the amount.";
        }
        $amount = null;
        $percent = null;
        $levelKey = null;
        $reviewId = null;
        $contractId = null;
        $note = null;

        if ($method === BonusWay::TYPED_AMOUNT) {
            $typed = $data['amount'] ?? null;
            if ($typed === null || $typed === '') {
                if ($strict) {
                    $problems[] = 'Enter the amount.';
                }
            } elseif (!is_numeric($typed) || (float) $typed <= 0 || (float) $typed > self::MAX_AMOUNT) {
                $problems[] = 'Enter an amount of more than zero.';
            } else {
                $amount = round((float) $typed, 2);
            }
        } elseif ($method === BonusWay::TYPED_PERCENT) {
            $typed = $data['percent'] ?? null;
            if ($typed === null || $typed === '') {
                if ($strict) {
                    $problems[] = 'Enter the share of basic pay.';
                }
            } elseif (!is_numeric($typed) || (float) $typed <= 0 || (float) $typed > self::MAX_PERCENT) {
                $problems[] = 'The share of basic pay must be more than 0 and at most ' . self::MAX_PERCENT . '%.';
            } else {
                $percent = round((float) $typed, 2);
                if ($basic !== null && $basic > 0) {
                    $amount = round($basic * $percent / 100, 2);
                }
            }
        } elseif ($method === BonusWay::REVIEW) {
            $reviewId = !empty($data['review_id']) ? (int) $data['review_id'] : null;
            if (!$reviewId) {
                if ($strict) {
                    $problems[] = 'Choose the performance review the bonus is for.';
                }
            } else {
                $row = $this->reviewsFor((int) $staff->id, $existing)->first(fn (array $candidate) => (int) $candidate['review']->id === $reviewId);
                if (!$row) {
                    $problems[] = 'Choose a finalised performance review of this staff member.';
                } elseif (!$row['usable']) {
                    $problems[] = $row['why'];
                } else {
                    $percent = $row['percent'];
                    $levelKey = $row['level']['key'];
                    if ($basic !== null && $basic > 0) {
                        $amount = round($basic * $percent / 100, 2);
                    }
                }
            }
        } elseif ($method === BonusWay::GRATUITY) {
            $rows = $this->gratuity->forStaff((int) $staff->id, CarbonImmutable::today(), $existing?->id);
            $asked = !empty($data['contract_id']) ? (int) $data['contract_id'] : null;
            $chosen = $asked ? $rows->first(fn (array $row) => (int) $row['contract']->id === $asked) : ($rows->count() === 1 ? $rows->first() : null);
            if ($rows->isEmpty()) {
                $problems[] = 'This staff member has no gratuity/service pay on a contract. Switch it on in the contract first.';
            } elseif (!$chosen) {
                if ($asked) {
                    $problems[] = 'Choose a contract that earns gratuity/service pay.';
                } elseif ($strict) {
                    $problems[] = 'Choose the contract the gratuity/service pay is for.';
                }
            } else {
                $contractId = (int) $chosen['contract']->id;
                $note = $chosen['text'];
                $basic = (float) $chosen['earned']['basic'];
                if ($chosen['owed'] <= 0) {
                    $problems[] = 'Nothing is owed on that contract: KES ' . number_format($chosen['earned']['amount'], 2) . ' earned so far, KES ' . number_format($chosen['requested'], 2) . ' already asked for or paid.';
                } else {
                    $amount = $chosen['owed'];
                }
            }
        } elseif (in_array($method, [BonusWay::SET_AMOUNT, BonusWay::SET_PERCENT, BonusWay::SET_DAYS], true)) {
            // A way HR added: the figure was set once, on the Settings tab
            $value = $way->value !== null ? (float) $way->value : null;
            $tooBig = $method === BonusWay::SET_AMOUNT ? self::MAX_AMOUNT : ($method === BonusWay::SET_PERCENT ? self::MAX_PERCENT : 365);
            $number = $value !== null ? rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.') : null;
            if ($value === null || $value <= 0 || $value > $tooBig) {
                $problems[] = "\"{$way->label}\" has no " . ($method === BonusWay::SET_AMOUNT ? 'amount' : ($method === BonusWay::SET_PERCENT ? 'share of basic pay' : 'number of days')) . ' set. Set it on the Settings tab.';
            } elseif ($method === BonusWay::SET_AMOUNT) {
                $amount = round($value, 2);
                $note = 'A set amount of KES ' . number_format($amount, 2);
            } elseif ($method === BonusWay::SET_PERCENT) {
                $percent = round($value, 2);
                $note = "{$number}% of basic pay";
                if ($basic !== null && $basic > 0) {
                    $amount = round($basic * $percent / 100, 2);
                }
            } else {
                $divisor = max(1, (int) config('exits.dues_days_divisor', 30));
                $note = "{$number} days of basic pay";
                if ($basic !== null && $basic > 0) {
                    $amount = round($basic / $divisor * $value, 2);
                    $note .= ' at KES ' . number_format($basic / $divisor, 2) . ' a day';
                }
            }
        } else {
            $problems[] = 'Choose how the amount is set.';
        }

        $needsBasic = in_array($method, [BonusWay::TYPED_PERCENT, BonusWay::REVIEW, BonusWay::SET_PERCENT, BonusWay::SET_DAYS], true);
        if ($amount === null && $needsBasic && ($percent !== null || $method === BonusWay::SET_DAYS) && $basic !== null && $basic <= 0) {
            $problems[] = 'Their basic pay is not set, so a share of it cannot be worked out.';
        }

        // The cap is a share of one month's basic pay, which says nothing about gratuity built up over a contract
        $cap = $method === BonusWay::GRATUITY ? null : BonusSetting::maxPercent();
        if ($amount !== null && $cap !== null && $basic !== null && $basic > 0 && $amount > round($basic * $cap / 100, 2) + 0.004) {
            $problems[] = 'More than the company limit: one bonus may be at most ' . rtrim(rtrim(number_format($cap, 2, '.', ''), '0'), '.') . '% of basic pay (KES ' . number_format($basic * $cap / 100, 2) . ').';
        }

        if ($period && $element) {
            $duplicate = BonusRequest::query()->where('staff_id', $staff->id)->where('period_id', $period->id)->where('element_id', $element->id)
                ->whereIn('status', BonusRequest::ACTIVE)->when($existing, fn ($query) => $query->where('id', '!=', $existing->id))->exists();
            if ($duplicate) {
                $problems[] = "There is already a bonus request for this staff member for {$month} paid as {$element->element_name}. Cancel it, or use another item or month.";
            } elseif ($this->itemExists($staff, $period, $element, $existing)) {
                $problems[] = "{$element->element_name} is already entered for this staff member in {$month} on the Monthly Items page.";
            }
        }

        return [
            'problems' => array_values(array_unique($problems)),
            'amount' => $amount,
            'basic' => $basic,
            'percent' => $percent,
            'level_key' => $levelKey,
            'review_id' => $reviewId,
            'contract_id' => $contractId,
            'note' => $note,
            'element' => $element,
            'method' => $method,
        ];
    }

    /** What stops any bonus being paid in this month for this person; sets $basic to their basic pay when a contract covers it. */
    private function periodProblems(Staff $staff, PayrollPeriod $period, ?string $month, ?float &$basic): array
    {
        $problems = [];
        if ((int) $period->current_status_id !== 5) {
            $problems[] = "The payroll for {$month} is not open yet.";
        } elseif ($this->periodLocked($period)) {
            $problems[] = "Payroll for {$month} has already been processed. Choose a later month.";
        }
        $contract = $this->contractFor((int) $staff->id, $period);
        if (!$contract) {
            $problems[] = "No contract covers {$month}, so payroll would not pay it.";
        } else {
            $basic = (float) $contract->basic_salary;
        }

        return $problems;
    }

    private function itemExists(Staff $staff, PayrollPeriod $period, PayrollElement $element, ?BonusRequest $existing): bool
    {
        return PayrollPeriodItem::where('period_id', $period->id)->where('element_id', $element->id)->where('staff_id', $staff->id)
            ->when($existing?->period_item_id, fn ($query) => $query->where('id', '!=', $existing->period_item_id))->exists();
    }

    /* ------------------------------------------------------------ who may do what */

    /** Why this person cannot approve or reject the request, or null when they can. */
    public function approvalDenial(User $user, BonusRequest $request): ?string
    {
        if (!$user->isAbleTo('approve_bonus_requests')) {
            return 'You do not have permission to approve bonus requests.';
        }
        if (!$request->isWaiting()) {
            return 'This request is not waiting for approval.';
        }
        if ($this->isOwn($user, $request)) {
            return 'You cannot decide a bonus for yourself.';
        }
        if ($request->requested_by && (int) $request->requested_by === (int) $user->id) {
            return 'The person who asked for the bonus cannot also approve it.';
        }

        return null;
    }

    /** Why this person cannot cancel the request, or null when they can. */
    public function cancelDenial(User $user, BonusRequest $request): ?string
    {
        $mine = $request->requested_by && (int) $request->requested_by === (int) $user->id;
        if (!$mine && !$user->isAbleTo('approve_bonus_requests')) {
            return 'You cannot cancel this request.';
        }
        if (!in_array($request->status, BonusRequest::ACTIVE, true)) {
            return 'This request is already ' . strtolower($request->status_label) . '.';
        }
        if ($request->status === BonusRequest::APPROVED) {
            $period = $request->period;
            if (!$period || $this->periodLocked($period)) {
                return 'Payroll for that month has already been processed, so the bonus can no longer be cancelled here.';
            }
        }

        return null;
    }

    private function isOwn(User $user, BonusRequest $request): bool
    {
        $staff = $user->linkedStaff();

        return $staff && (int) $staff->id === (int) $request->staff_id;
    }

    /* ----------------------------------------------------------------- the steps */

    /** Ask for a bonus. $data: period_id, element_id, basis, amount, percent, review_id, reason. */
    public function create(Staff $staff, array $data, User $by): BonusRequest
    {
        $reason = trim((string) ($data['reason'] ?? ''));
        if (mb_strlen($reason) < self::MIN_TEXT) {
            throw ValidationException::withMessages(['reason' => ['Say what the bonus is for (at least ' . self::MIN_TEXT . ' characters).']]);
        }
        if ((int) ($by->linkedStaff()?->id ?? 0) === (int) $staff->id) {
            throw ValidationException::withMessages(['bonus' => ['You cannot ask for a bonus for yourself.']]);
        }

        $period = !empty($data['period_id']) ? PayrollPeriod::find((int) $data['period_id']) : null;
        $quote = $this->quote($staff, $period, $data);
        if ($quote['problems'] || $quote['amount'] === null) {
            throw ValidationException::withMessages(['bonus' => $quote['problems'] ?: ['Their basic pay is not known, so the amount cannot be worked out.']]);
        }

        $basis = (string) $data['basis'];

        return DB::transaction(function () use ($staff, $period, $quote, $basis, $reason, $by) {
            $request = BonusRequest::create([
                'staff_id' => $staff->id,
                'period_id' => $period->id,
                'payroll_month' => $period->start_date->copy()->startOfMonth()->toDateString(),
                'element_id' => $quote['element']->id,
                'basis' => $basis,
                'percent' => $quote['percent'],
                'basic_salary' => in_array($quote['method'], [BonusWay::TYPED_AMOUNT, BonusWay::SET_AMOUNT], true) ? null : $quote['basic'],
                'review_id' => $quote['review_id'],
                'level_key' => $quote['level_key'],
                'contract_id' => $quote['contract_id'],
                'basis_note' => $quote['note'],
                'amount' => $quote['amount'],
                'reason' => $reason,
                'status' => BonusRequest::WITH_APPROVER,
                'requested_by' => $by->id,
            ]);
            $this->log($request, 'requested', $reason, $by->id, $this->describe($request));
            $this->notifications->notify('requested', $request, $by);

            return $request;
        });
    }

    /** Approve it: the amount goes onto the month's one-time items, so payroll pays it. */
    public function approve(BonusRequest $request, User $user, ?string $note = null): BonusRequest
    {
        $this->deny($this->approvalDenial($user, $request));

        return DB::transaction(function () use ($request, $user, $note) {
            $request = $this->fresh($request, [BonusRequest::WITH_APPROVER]);
            $problems = $this->approvalProblems($request);
            if ($problems) {
                throw ValidationException::withMessages(['request' => $problems]);
            }

            $note = $this->clean($note);
            $item = PayrollPeriodItem::create([
                'period_id' => $request->period_id,
                'staff_id' => $request->staff_id,
                'element_id' => $request->element_id,
                'amount' => $request->amount,
                'note' => mb_substr('Bonus request: ' . $request->reason, 0, 250),
                'created_by' => $user->id,
            ]);
            $request->update([
                'status' => BonusRequest::APPROVED, 'approved_by' => $user->id, 'approved_at' => now(), 'approver_note' => $note, 'period_item_id' => $item->id,
            ]);
            $this->log($request, 'approved', $note, $user->id, 'Added to the ' . $request->payroll_month->format('F Y') . ' payroll');
            $this->notifications->notify('approved', $request, $user);

            return $request;
        });
    }

    /** What stops an approval going through now, checked again at the moment of approving. The amount asked for is kept as it is. */
    private function approvalProblems(BonusRequest $request): array
    {
        $staff = $request->staff;
        $period = $request->period;
        $element = $request->element;
        $problems = [];
        if (!$staff || (int) $staff->current_status_id !== 1) {
            $problems[] = 'This staff member is no longer current staff.';
        }
        if (!$period) {
            return array_merge($problems, ['The payroll month no longer exists.']);
        }
        $month = $period->start_date?->format('F Y');
        $basic = null;
        if ($staff) {
            $problems = array_merge($problems, $this->periodProblems($staff, $period, $month, $basic));
        }
        if (!$element || !$this->earnings()->contains('id', $element->id)) {
            $problems[] = 'The item this bonus is paid as is no longer a one-time earning.';
        } elseif ($staff && $this->itemExists($staff, $period, $element, $request)) {
            $problems[] = "{$element->element_name} is already entered for this staff member in {$month} on the Monthly Items page.";
        }
        if ($request->basis === BonusRequest::BASIS_REVIEW && $request->review_id) {
            $row = $this->reviewsFor((int) $request->staff_id, $request)->first(fn (array $candidate) => (int) $candidate['review']->id === (int) $request->review_id);
            if (!$row) {
                $problems[] = 'The performance review this bonus is based on is no longer finalised.';
            } elseif ($row['why'] !== null && !str_starts_with($row['why'], 'No bonus share')) {
                $problems[] = $row['why'];
            }
        }

        if ($request->basis === BonusRequest::BASIS_GRATUITY) {
            $row = $this->gratuity->forStaff((int) $request->staff_id, CarbonImmutable::today(), (int) $request->id)->first(fn (array $candidate) => (int) $candidate['contract']->id === (int) $request->contract_id);
            if (!$row) {
                $problems[] = 'The contract no longer has gratuity/service pay terms.';
            } elseif ((float) $request->amount > $row['owed'] + 0.004) {
                $problems[] = 'Only KES ' . number_format($row['owed'], 2) . ' of gratuity/service pay is owed on that contract now. Reject this request and ask again.';
            }
        }

        return array_values(array_unique($problems));
    }

    public function reject(BonusRequest $request, User $user, string $reason): BonusRequest
    {
        $this->deny($this->approvalDenial($user, $request));
        $reason = trim($reason);
        if (mb_strlen($reason) < self::MIN_TEXT) {
            throw ValidationException::withMessages(['reason' => ['Write the reason (at least ' . self::MIN_TEXT . ' characters).']]);
        }

        return DB::transaction(function () use ($request, $user, $reason) {
            $request = $this->fresh($request, [BonusRequest::WITH_APPROVER]);
            $request->update(['status' => BonusRequest::REJECTED, 'rejected_by' => $user->id, 'rejected_at' => now(), 'rejected_reason' => $reason]);
            $this->log($request, 'rejected', $reason, $user->id);
            $this->notifications->notify('rejected', $request, $user);

            return $request;
        });
    }

    /** Withdraw it. After approval it also comes off the month's payroll, as long as payroll has not been processed. */
    public function cancel(BonusRequest $request, User $user): BonusRequest
    {
        $this->deny($this->cancelDenial($user, $request));

        return DB::transaction(function () use ($request, $user) {
            $request = $this->fresh($request, BonusRequest::ACTIVE);
            // Re-checked on the row just locked: another person may have approved it, or payroll may have run, in the meantime
            $this->deny($this->cancelDenial($user, $request));

            $removed = false;
            if ($request->status === BonusRequest::APPROVED && $request->period_item_id) {
                $item = PayrollPeriodItem::find($request->period_item_id);
                if ($item) {
                    $item->delete();
                    $removed = true;
                }
            }
            $request->update(['status' => BonusRequest::CANCELLED, 'cancelled_by' => $user->id, 'cancelled_at' => now()]);
            $this->log($request, 'cancelled', null, $user->id, $removed ? 'Taken off the ' . $request->payroll_month->format('F Y') . ' payroll' : null);
            $this->notifications->notify('cancelled', $request, $user);

            return $request;
        });
    }

    /* ------------------------------------------------------------------- reading */

    /** The requests this person can decide now. */
    public function waitingFor(User $user): Collection
    {
        return BonusRequest::with('staff')->where('status', BonusRequest::WITH_APPROVER)->orderBy('id')->get()
            ->filter(fn (BonusRequest $request) => $this->approvalDenial($user, $request) === null)->values();
    }

    /** Where the bonus stands in payroll, for the request page. */
    public function payrollState(BonusRequest $request): ?string
    {
        if ($request->status !== BonusRequest::APPROVED) {
            return null;
        }
        $month = $request->payroll_month?->format('F Y');
        if (!$request->item) {
            return "It is no longer on the {$month} payroll. Cancel this request and raise it again if it is still to be paid.";
        }
        $period = $request->period;

        return $period && $this->periodLocked($period)
            ? "Paid with the {$month} payroll (payroll has been processed)."
            : "On the {$month} payroll. It is paid when that month's payroll is processed.";
    }

    /* ------------------------------------------------------------------- helpers */

    private function describe(BonusRequest $request): string
    {
        $amount = 'KES ' . number_format((float) $request->amount, 2);

        return match ($request->basis) {
            BonusRequest::BASIS_PERCENT => "{$amount}: {$request->percent}% of basic pay",
            BonusRequest::BASIS_REVIEW => "{$amount}: {$request->percent}% of basic pay, the share set for the {$request->level_key} level",
            BonusRequest::BASIS_GRATUITY => "{$amount}: gratuity/service pay owed on the contract",
            BonusRequest::BASIS_FIXED => "{$amount}: a fixed amount",
            default => "{$amount}: " . BonusWay::labelOf($request->basis) . ($request->basis_note ? ", {$request->basis_note}" : ''),
        };
    }

    /** The request, locked and re-read, and still at the status the step needs (another person may have acted in the meantime). */
    private function fresh(BonusRequest $request, array|string $statuses): BonusRequest
    {
        $locked = BonusRequest::with(['staff', 'period', 'element'])->lockForUpdate()->findOrFail($request->id);
        if (!in_array($locked->status, (array) $statuses, true)) {
            throw ValidationException::withMessages(['request' => ['Someone else has already dealt with this request. It is now: ' . $locked->status_label . '.']]);
        }

        return $locked;
    }

    private function deny(?string $message): void
    {
        if ($message !== null) {
            throw ValidationException::withMessages(['request' => [$message]]);
        }
    }

    private function clean(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }

    private function log(BonusRequest $request, string $event, ?string $reason, ?int $userId, ?string $details = null): void
    {
        BonusRequestEvent::create(['request_id' => $request->id, 'event' => $event, 'reason' => $reason, 'details' => $details, 'user_id' => $userId, 'created_at' => now()]);
    }
}
