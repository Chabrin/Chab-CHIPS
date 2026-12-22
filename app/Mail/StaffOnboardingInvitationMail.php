<?php

namespace App\Mail;

use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Mime\Email;

/**
 * The private onboarding link, sent to someone HR has invited to fill in their own staff details.
 *
 * It is branded as Chabrin (logo, colours, a button), with a plain-text version for mail apps that do not show the styled one. The logo
 * travels inside the email, because a link to a picture on this site would not load for a recipient when the site is not reachable
 * from outside. The sender's name is set here so it always reads as the company, whatever the mail settings call the application.
 */
class StaffOnboardingInvitationMail extends Mailable
{
    use Queueable, SerializesModels;

    /** The name the email comes from. */
    public const SENDER_NAME = 'Chabrin Agencies Limited';

    /** How the page finds the logo that travels inside the email. */
    public const LOGO_CID = 'chabrin-logo@chabrin.mail';

    private const LOGO_FILE = 'assets/images/logo/chabrin-logo-cropped.png';

    /**
     * @param string $onboardingUrl the private link
     * @param CarbonInterface|null $expiresAt when the link stops working, shown in the email; null falls back to "72 hours"
     */
    public function __construct(public string $onboardingUrl, public ?CarbonInterface $expiresAt = null) {}

    public function build(): self
    {
        $logo = public_path(self::LOGO_FILE);
        $hasLogo = is_file($logo);

        // The logo goes inside the email as a picture with no file name, so it is shown in the message and not also listed as an attachment
        if ($hasLogo) {
            $this->withSymfonyMessage(fn (Email $email) => $email->addPart((new InlineLogoPart(file_get_contents($logo), null, 'image/png'))->setContentId(self::LOGO_CID)->asInline()));
        }

        return $this->from(config('mail.from.address'), self::SENDER_NAME)
            ->subject('Complete your staff onboarding')
            ->view('emails.staff-onboarding-invitation')
            ->text('emails.staff-onboarding-invitation-text')
            ->with(['logoSrc' => $hasLogo ? 'cid:' . self::LOGO_CID : null]);
    }

    /** When the link ends, in words ("Thursday, 24 December 2026 at 14:02 EAT"), or null when it is not known. */
    public function expiryText(): ?string
    {
        return $this->expiresAt?->copy()->timezone(config('app.timezone'))->format('l, j F Y \a\t H:i T');
    }
}
