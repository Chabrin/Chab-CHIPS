<?php

namespace App\Jobs;

use App\Mail\StaffOnboardingInvitationMail;
use App\Models\Notification;
use App\Models\StaffOnboardingInvitation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Sends one onboarding link after the page has already answered, so HR is not left waiting on the mail server.
 *
 * The invitation is saved as "sending". It becomes "sent" only once the email has really gone out, and "mail_failed" if every
 * attempt fails. The person who sent it is told in the bell when this ran in the background, because the page they were on
 * has long gone. The payload is encrypted because it carries the private link.
 */
class SendStaffOnboardingInvitation implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** A stalled mail server must not hold the worker for ever. */
    public int $timeout = 90;

    public function __construct(public int $invitationId, private string $url) {}

    /** @return array<int, int> seconds to wait before the second and third attempt */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(): void
    {
        $invitation = StaffOnboardingInvitation::find($this->invitationId);

        // Cancelled while it waited, or already dealt with: nothing to send
        if (!$invitation || $invitation->status !== 'sending') {
            return;
        }

        Mail::to($invitation->recipient_email)->send(new StaffOnboardingInvitationMail($this->url, $invitation->expires_at));
        $invitation->update(['status' => 'sent']);

        $this->tell($invitation, 'StaffOnboardingInvitationSent', 'Onboarding link sent',
            'The private onboarding link was emailed to ' . $invitation->recipient_email . '. It expires on ' . $invitation->expires_at->format('d M Y, H:i') . '.');
    }

    public function failed(?\Throwable $exception): void
    {
        $invitation = StaffOnboardingInvitation::find($this->invitationId);

        if ($invitation && $invitation->status === 'sending') {
            $invitation->update(['status' => 'mail_failed']);
        }

        Log::error('Staff onboarding invitation delivery failed.', ['invitation_id' => $this->invitationId, 'exception' => $exception ? get_class($exception) : null]);

        if ($invitation) {
            $this->tell($invitation, 'StaffOnboardingInvitationFailed', 'Onboarding link not sent',
                'The email to ' . $invitation->recipient_email . ' could not be sent, so no link was issued. It is listed under Cancelled or failed as Email failed. Check the mail settings and send it again.');
        }
    }

    /**
     * Tell whoever sent it. Only when the work happened in the background: on a sync queue the person is still looking at the
     * page, which says the same thing. Never allowed to break the send itself.
     */
    private function tell(StaffOnboardingInvitation $invitation, string $type, string $title, string $message): void
    {
        if (!$this->job || $this->job->getConnectionName() === 'sync' || !$invitation->invited_by) {
            return;
        }

        try {
            $user = User::find($invitation->invited_by);
            if (!$user) {
                return;
            }
            Notification::create([
                'type' => $type, 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
                'title' => $title, 'message' => $message, 'data' => ['invitation_id' => $invitation->id],
                'action_url' => route('staff.onboarding.index', $type === 'StaffOnboardingInvitationFailed' ? ['show' => 'closed'] : [], false),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Could not notify about an onboarding invitation: ' . $e->getMessage());
        }
    }
}
