<?php

namespace App\Services\SalaryAdvances;

use App\Models\Notification;
use App\Models\SalaryAdvance;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The bell alerts for a salary advance. In-app only: nothing here sends an email.
 */
class AdvanceNotifications
{
    /** Logins, not blocked, whose role holds the permission. */
    public function usersWith(string $permission): Collection
    {
        return User::query()->where(fn ($q) => $q->whereNull('block')->orWhere('block', 0))
            ->whereHas('roles.permissions', fn ($q) => $q->where('name', $permission))->get();
    }

    /** The logins of these staff members. */
    public function usersOfStaff(iterable $staffIds): Collection
    {
        $ids = collect($staffIds)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        return User::query()->where(fn ($q) => $q->whereNull('block')->orWhere('block', 0))
            ->where(fn ($q) => $q->whereHas('staffLink', fn ($link) => $link->whereIn('staff_id', $ids))->orWhereIn('staff_id', $ids))->get();
    }

    /** What happened, to whom it matters. $extra carries who can decide at the supervisor step for a new request. */
    public function notify(string $event, SalaryAdvance $advance, array $extra = []): void
    {
        $advance->loadMissing('staff');
        $name = $advance->staff?->full_names ?? 'A staff member';
        $amount = 'KES ' . number_format($advance->final_amount, 2);
        $month = $advance->payroll_month?->format('F Y');
        // Relative links, so they work from whatever address the system is opened on
        $manage = route('salary-advances.show', $advance->token, false);
        $mine = route('self-service.salary-advancements', [], false);
        $requester = $this->usersOfStaff([$advance->staff_id]);

        switch ($event) {
            case 'requested':
                $this->send($requester, $event, 'Your salary advance request was sent', "Your request for {$amount} was sent and is " . ($advance->status === SalaryAdvance::WITH_SUPERVISOR ? 'waiting for your supervisor.' : 'waiting for HR.'), $mine, $advance);
                if ($advance->status === SalaryAdvance::WITH_SUPERVISOR) {
                    $this->send($this->usersOfStaff($extra['supervisor_staff_ids'] ?? []), $event, 'Salary advance to approve', "{$name} asked for {$amount} from the {$month} pay.", $mine, $advance);
                } else {
                    $this->send($this->usersWith('approve_salary_advances'), $event, 'Salary advance waiting for HR', "{$name} asked for {$amount} from the {$month} pay.", $manage, $advance);
                }
                if ($advance->is_emergency) {
                    $this->send($this->usersWith('override_salary_advances'), 'emergency', 'Emergency salary advance request', "{$name} asked for {$amount} as an emergency. Reason: {$advance->emergency_reason}", $manage, $advance);
                }
                break;
            case 'with_hr':
                $this->send($this->usersWith('approve_salary_advances'), $event, 'Salary advance waiting for HR', "{$name}'s request for {$amount} was approved by the supervisor.", $manage, $advance);
                break;
            case 'with_accountant':
                $this->send($this->usersWith('pay_salary_advances'), $event, 'Salary advance to pay', "{$name}'s advance of {$amount} was approved and is waiting to be paid.", $manage, $advance);
                $this->send($requester, $event, 'Your salary advance was approved', "Your request for {$amount} was approved and is waiting for the accountant to pay it.", $mine, $advance);
                break;
            case 'paid':
                $this->send($requester, $event, 'Your salary advance was paid', "{$amount} was paid. It will be taken from the " . ($advance->recover_month?->format('F Y') ?? $month) . ' pay.', $mine, $advance);
                break;
            case 'rejected':
                $this->send($requester, $event, 'Your salary advance was not approved', "Your request for {$amount} was rejected. Reason: {$advance->rejected_reason}", $mine, $advance);
                break;
            case 'cancelled':
                $this->send($requester, $event, 'Your salary advance request was cancelled', "Your request for {$amount} was cancelled.", $mine, $advance);
                break;
        }
    }

    private function send(iterable $users, string $type, string $title, string $message, string $url, SalaryAdvance $advance): void
    {
        foreach (collect($users)->unique('id') as $user) {
            Notification::create([
                'type' => 'SalaryAdvance' . ucfirst($type),
                'notifiable_type' => User::class,
                'notifiable_id' => $user->id,
                'data' => ['salary_advance_id' => $advance->id, 'staff_id' => $advance->staff_id],
                'title' => $title,
                'message' => $message,
                'action_url' => $url,
            ]);
        }
    }
}
