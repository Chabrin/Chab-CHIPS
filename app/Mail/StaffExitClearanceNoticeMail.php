<?php

namespace App\Mail;

use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Mime\Email;

/**
 * The notice to clear, sent to a person whose exit is a way of leaving that sends one (Absconded): they are asked to come and clear with the
 * company within a number of days, and told what happens if they do not.
 *
 * It looks like the onboarding invitation (the Chabrin logo travels inside the email, the sender reads as the company) and has a plain-text
 * version for mail apps that do not show the styled one. The wording is HR's first draft: HR or the company's lawyer may change it.
 */
class StaffExitClearanceNoticeMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param string $name the person's full name
     * @param CarbonInterface|null $lastDay their last recorded working day, or null when not known
     * @param CarbonInterface $due the last day they have to clear
     * @param int $days how many days they are given
     * @param string|null $contact where to go (the HR office address or number), or null to leave the line out
     */
    public function __construct(
        public string $name,
        public ?CarbonInterface $lastDay,
        public CarbonInterface $due,
        public int $days,
        public ?string $contact = null,
    ) {}

    public function build(): self
    {
        $logo = public_path('assets/images/logo/chabrin-logo-cropped.png');
        $hasLogo = is_file($logo);

        // The logo goes inside the email as a picture with no file name, so it is shown in the message and not also listed as an attachment
        if ($hasLogo) {
            $this->withSymfonyMessage(fn (Email $email) => $email->addPart((new InlineLogoPart(file_get_contents($logo), null, 'image/png'))
                ->setContentId(StaffOnboardingInvitationMail::LOGO_CID)->asInline()));
        }

        return $this->from(config('mail.from.address'), StaffOnboardingInvitationMail::SENDER_NAME)
            ->subject('Notice to clear with Chabrin Agencies Limited by ' . $this->dueText())
            ->view('emails.staff-exit-clearance-notice')
            ->text('emails.staff-exit-clearance-notice-text')
            ->with([
                'logoSrc' => $hasLogo ? 'cid:' . StaffOnboardingInvitationMail::LOGO_CID : null,
                'displayName' => $this->displayName(),
                'dueText' => $this->dueText(),
                'lastDayText' => $this->lastDayText(),
            ]);
    }

    /**
     * The name as it opens the letter. Staff names are often stored in capitals ("CYNTHIA BITUTU"), which reads as shouting in a letter, so a
     * name that is all capitals is written in title case; a name typed in mixed case is left exactly as it is.
     */
    public function displayName(): string
    {
        $name = trim($this->name);

        return $name !== '' && $name === mb_strtoupper($name) ? mb_convert_case(mb_strtolower($name), MB_CASE_TITLE) : $name;
    }

    /** The last day to clear, in words ("Friday, 15 January 2027"). */
    public function dueText(): string
    {
        return $this->due->copy()->timezone(config('app.timezone'))->format('l, j F Y');
    }

    /** Their last recorded working day, in words, or null. */
    public function lastDayText(): ?string
    {
        return $this->lastDay?->copy()->timezone(config('app.timezone'))->format('j F Y');
    }
}
