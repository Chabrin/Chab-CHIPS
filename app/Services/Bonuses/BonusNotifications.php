<?php

namespace App\Services\Bonuses;

use App\Models\BonusRequest;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The bell alerts for a bonus request. In-app only: nothing here sends an email, and the staff member the bonus is for is never told.
 */
class BonusNotifications
{
    /** Logins, not blocked, whose role holds the permission. */
    public function usersWith(string $permission): Collection
    {
        return User::query()->where(fn ($q) => $q->whereNull('block')->orWhere('block', 0))
            ->whereHas('roles.permissions', fn ($q) => $q->where('name', $permission))->get();
    }

    /** What happened, to whom it matters. $by is the person who did it. */
    public function notify(string $event, BonusRequest $request, ?User $by = null): void
    {
        $request->loadMissing(['staff', 'element']);
        $name = $request->staff?->full_names ?? 'A staff member';
        $amount = 'KES ' . number_format((float) $request->amount, 2);
        $month = $request->payroll_month?->format('F Y');
        // Relative links, so they work from whatever address the system is opened on
        $link = route('bonus-requests.show', $request->token, false);
        $requester = $request->requested_by ? User::find($request->requested_by) : null;

        switch ($event) {
            case 'requested':
                $approvers = $this->usersWith('approve_bonus_requests')->reject(function (User $user) use ($request) {
                    // The person who asked cannot approve it, and nobody approves a bonus for themselves: leave them out
                    return (int) $user->id === (int) $request->requested_by || (int) ($user->linkedStaff()?->id ?? 0) === (int) $request->staff_id;
                });
                $this->send($approvers, $event, 'Bonus waiting for approval', "A bonus of {$amount} for {$name} ({$month} pay) is waiting for your approval.", $link, $request);
                break;
            case 'approved':
                $this->send([$requester], $event, 'Bonus approved', "The bonus of {$amount} for {$name} was approved and added to the {$month} payroll.", $link, $request);
                break;
            case 'rejected':
                $this->send([$requester], $event, 'Bonus not approved', "The bonus of {$amount} for {$name} was rejected. Reason: {$request->rejected_reason}", $link, $request);
                break;
            case 'cancelled':
                // Only worth a bell when someone else cancelled it
                if ($by && $requester && (int) $by->id !== (int) $requester->id) {
                    $this->send([$requester], $event, 'Bonus cancelled', "The bonus of {$amount} for {$name} ({$month} pay) was cancelled.", $link, $request);
                }
                break;
        }
    }

    private function send(iterable $users, string $type, string $title, string $message, string $url, BonusRequest $request): void
    {
        foreach (collect($users)->filter()->unique('id') as $user) {
            Notification::create([
                'type' => 'BonusRequest' . ucfirst($type),
                'notifiable_type' => User::class,
                'notifiable_id' => $user->id,
                'data' => ['bonus_request_id' => $request->id, 'staff_id' => $request->staff_id],
                'title' => $title,
                'message' => $message,
                'action_url' => $url,
            ]);
        }
    }
}
