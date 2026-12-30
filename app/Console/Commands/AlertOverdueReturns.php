<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ReturnDueService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The morning bell alert about landlord returns that are past their due date and not paid. Whoever holds one is told how many are waiting
 * on them (for a merged return, also whoever holds a property return inside it that is not approved); HR Managers and Directors are told the total. One alert each: it is updated while it is unread, comes back the next morning
 * once read, and is cleared when nothing is overdue any more. The counts are the dashboard card's (ReturnDueService). The bell only.
 */
class AlertOverdueReturns extends ExpiryReminderCommand
{
    protected $signature = 'returns:alert-overdue {--dry-run : Show the counts without saving notifications}';

    protected $description = 'Alert the people holding overdue landlord returns, and HR Managers and Directors, in the bell';

    private ReturnDueService $due;

    private ?Collection $users = null;

    /**
     * Inject the service that works out due dates and who holds each return.
     */
    public function __construct(ReturnDueService $due) {
        parent::__construct();
        $this->due = $due;
    }

    /**
     * Every unblocked login that works with returns.
     */
    protected function recipients(): Collection {
        return $this->users ??= User::where('block', 0)->whereIn('id', DB::table('cb_role_user')->select('user_id'))->get()
            ->filter(fn (User $user) => $this->due->viewer($user)['visible'])->values();
    }

    /**
     * Each person's own counts, by login id.
     */
    protected function summary(): array {
        $delayed = $this->due->delayedMergedReturns();

        return ['people' => $this->recipients()->mapWithKeys(fn (User $user) => [$user->id => $this->due->overdueAlert($user, $delayed)])->all()];
    }

    /**
     * Nothing is said to everybody: see reminderFor().
     */
    protected function message(array $summary): ?string {
        return null;
    }

    /**
     * The person's own counts, message and link.
     */
    protected function reminderFor(User $user, array $summary, ?string $message): array {
        $alert = $summary['people'][$user->id];

        return [$alert, $this->personalMessage($alert), $alert['url']];
    }

    /**
     * The line one person sees, or null when nothing concerns them.
     */
    private function personalMessage(array $alert): ?string {
        $count = $alert['granular'] ? $alert['overdue'] : $alert['overdue_mine'];
        $new = $alert['granular'] ? $alert['yesterday'] : $alert['yesterday_mine'];
        if ($count === 0) {
            return null;
        }

        $text = $count . ($count === 1 ? ' landlord return is overdue and ' : ' landlord returns are overdue and ') . ($alert['granular'] ? 'not paid.' : 'waiting on you.');
        if ($new > 0) {
            $text .= $count === 1 ? ' It was due yesterday.' : ' ' . $new . ($new === 1 ? ' was' : ' were') . ' due yesterday.';
        }
        if ($alert['granular'] && $alert['overdue_mine'] > 0) {
            $text .= ' ' . $alert['overdue_mine'] . ' waiting on you.';
        }

        return $text;
    }

    /**
     * The notification type: one alert of this kind per person.
     */
    protected function notificationType(): string {
        return 'ReturnsOverdueSummary';
    }

    /**
     * The heading in the bell.
     */
    protected function notificationTitle(): string {
        return 'Overdue returns';
    }

    /**
     * What an unread alert is changed to once nothing is left.
     */
    protected function resolvedMessage(): string {
        return 'No overdue landlord returns are waiting on you now.';
    }

    /**
     * The line printed when the command runs.
     */
    protected function summaryLine(array $summary): string {
        $people = collect($summary['people']);
        $told = $people->filter(fn (array $alert) => $this->personalMessage($alert) !== null)->count();

        return 'Overdue returns: ' . ($people->max('overdue') ?? 0) . " in all; {$told} of {$people->count()} people to alert.";
    }
}
