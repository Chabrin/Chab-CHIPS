<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The bell reminder to the HR Manager and the Directors about something that is about to run out or already has (work permits, tax
 * exemption certificates). One summary each: it is updated while it is unread, a read one is not repeated the same Nairobi day, and it is
 * cleared when nothing needs attention any more. What is counted and said is up to the command that extends this.
 */
abstract class ExpiryReminderCommand extends Command
{
    /** The counts for the reminder (and the people behind them). */
    abstract protected function summary(): array;

    /** The one line the bell shows, or null when nothing needs attention. */
    abstract protected function message(array $summary): ?string;

    /** The notification type: one reminder of each kind per person. */
    abstract protected function notificationType(): string;

    /** The heading of the reminder in the bell. */
    abstract protected function notificationTitle(): string;

    /** What a reminder is changed to once there is nothing left to report. */
    abstract protected function resolvedMessage(): string;

    /** The line printed when the command runs. */
    abstract protected function summaryLine(array $summary): string;

    /** Who is told: the HR Manager and the Directors, unless a command says otherwise. */
    protected function recipients(): Collection
    {
        return User::where('block', 0)->whereHas('roles', fn ($query) => $query->whereIn('name', ['hr_manager', 'directors']))->get();
    }

    /** Where the reminder in the bell leads: the staff list, unless a command says otherwise. */
    protected function actionUrl(): string
    {
        return route('staff.index');
    }

    /**
     * What one person is told: the summary kept with the reminder, its message (null for nothing to say) and where it leads. Everybody
     * is told the same unless a command says otherwise.
     */
    protected function reminderFor(User $user, array $summary, ?string $message): array {
        return [$summary, $message, $this->actionUrl()];
    }

    public function handle(): int
    {
        $summary = $this->summary();
        $this->info($this->summaryLine($summary));
        $message = $this->message($summary);

        $recipients = $this->recipients();
        if ($recipients->isEmpty()) {
            $this->warn('Nobody to tell was found (no unblocked HR Manager, Directors or committee members). No notifications created.');

            return self::SUCCESS;
        }

        $totals = ['created' => 0, 'updated' => 0, 'resolved' => 0, 'skipped' => 0];
        foreach ($recipients as $user) {
            $result = $this->option('dry-run') ? 'skipped' : DB::transaction(fn () => $this->deliver($user, ...$this->reminderFor($user, $summary, $message)));
            $totals[$result]++;
        }
        $this->info(($this->option('dry-run') ? 'Preview, nothing saved. ' : '') . "Notifications: created {$totals['created']}, updated {$totals['updated']}, resolved {$totals['resolved']}, unchanged {$totals['skipped']}.");

        return self::SUCCESS;
    }

    private function deliver(User $user, array $summary, ?string $message, string $actionUrl): string
    {
        User::whereKey($user->id)->lockForUpdate()->firstOrFail();
        $notifications = Notification::where('type', $this->notificationType())->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->id);
        $unread = (clone $notifications)->unread()->orderByDesc('id')->first();

        if ($message === null) {
            if (!$unread) {
                return 'skipped';
            }
            $unread->update(['read_at' => now(), 'data' => $summary, 'message' => $this->resolvedMessage()]);

            return 'resolved';
        }

        // Once read, do not add another on the same Nairobi calendar day
        $dayStart = CarbonImmutable::today('Africa/Nairobi');
        if (!$unread && (clone $notifications)->where(function ($query) use ($dayStart) {
            $query->where(fn ($q) => $q->where('created_at', '>=', $dayStart)->where('created_at', '<', $dayStart->addDay()))
                ->orWhere(fn ($q) => $q->where('read_at', '>=', $dayStart)->where('read_at', '<', $dayStart->addDay()));
        })->exists()) {
            return 'skipped';
        }

        $attributes = [
            'data' => $summary,
            'title' => $this->notificationTitle(),
            'message' => $message,
            'action_url' => $actionUrl,
        ];
        if ($unread) {
            $unread->update($attributes);

            return 'updated';
        }
        Notification::create($attributes + ['type' => $this->notificationType(), 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id]);

        return 'created';
    }
}
