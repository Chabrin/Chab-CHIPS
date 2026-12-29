<?php

namespace App\Services;

use App\Models\EmailLog;
use App\Models\ReturnSummary;
use App\Models\SystemControl;
use App\Services\Comms\EmailService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Emails a paid return to its client as a PDF locked with the last 4 digits of the client's mobile number.
 * Nothing is ever sent unless the system runs in production. Sending on voucher approval also needs the
 * System Controls switch; the button on the processed return does not.
 */
class ReturnEmailService
{
    /** The System Controls switch for sending on voucher approval. */
    public const SETTING = 'returns_auto_email';

    protected ReturnPdfService $pdfs;
    protected EmailService $email;

    /**
     * @param ReturnPdfService $pdfs
     * @param EmailService $email
     */
    public function __construct(ReturnPdfService $pdfs, EmailService $email) {
        $this->pdfs = $pdfs;
        $this->email = $email;
    }

    /**
     * Whether this system may send returns at all.
     */
    public function environmentAllows(): bool {
        return app()->environment('production');
    }

    /**
     * Whether returns are sent by themselves when their payment voucher is approved.
     */
    public function automaticEnabled(): bool {
        return (string) SystemControl::where('setting', self::SETTING)->value('value') === '1';
    }

    /**
     * Send a return after its voucher was approved. Does nothing outside production, with the switch off, or when
     * the return has already been emailed. A client who cannot be sent to is recorded in the email log.
     *
     * @param int $returnId
     * @param int|null $sentBy the approver, shown as the sender in the email log
     */
    public function sendAutomatically(int $returnId, ?int $sentBy = null): void {
        if (!$this->environmentAllows() || !$this->automaticEnabled()) {
            return;
        }

        $return = ReturnSummary::find($returnId);
        if (!$return || $this->lastSentAt($return)) {
            return;
        }

        [$ok, $message] = $this->send($return, $sentBy);

        if (!$ok) {
            Log::warning('Return was not emailed to the client', ['return_code' => $return->return_code, 'reason' => $message]);

            // A failed attempt is already logged by EmailService; record the ones that never got that far
            if (!EmailLog::where('entity_type', 'return')->where('entity_id', $return->id)->where('status', 'failed')->exists()) {
                $this->logNotSent($return, $message, $sentBy);
            }
        }
    }

    /**
     * Email a paid return to its client.
     *
     * @param ReturnSummary $return
     * @param int|null $sentBy
     * @return array [$ok, $message]
     */
    public function send(ReturnSummary $return, ?int $sentBy = null): array {
        $recipient = $this->recipient($return);
        if ($recipient['problem']) {
            return [false, $recipient['problem']];
        }

        $pdf = $this->pdfs->render($return, ReturnStatementService::PART_ALL, $recipient['password']);
        $period = date('F Y', mktime(0, 0, 0, (int) $return->month, 1, (int) $return->year));

        [$ok, $error] = $this->email->send(
            $recipient['email'],
            $recipient['name'],
            'Your return for ' . $period,
            '<p>Dear ' . e($recipient['name']) . ',</p>'
                . '<p>Please find attached your return for ' . e($period) . ' (' . e($return->return_code) . ').</p>'
                . '<p>The document is password protected. The password is the <strong>last 4 digits of your mobile number</strong> as we have it on record.</p>'
                . '<p>Thank you.</p>',
            'return',
            null,
            'landlord',
            $recipient['client_id'],
            null,
            null,
            $pdf['content'],
            $pdf['filename'],
            'application/pdf',
            'return',
            $return->id,
            $sentBy
        );

        return $ok ? [true, 'The return was emailed to ' . $recipient['email'] . '.'] : [false, 'The email could not be sent: ' . $error];
    }

    /**
     * Who a return would go to, and why it cannot be sent when it cannot.
     *
     * @param ReturnSummary $return
     */
    public function recipient(ReturnSummary $return): array {
        $client = DB::table('sys_pm_clients')->where('reference_number', $return->landlord_code)->first(['id', 'names', 'email_address', 'mobile_number']);
        $email = trim((string) ($client->email_address ?? ''));
        $email = filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
        $password = $this->password($client->mobile_number ?? null);

        $problem = match (true) {
            !$this->environmentAllows() => 'Returns can only be emailed from the live (production) system.',
            (int) $return->paid_status !== 1 || !in_array($return->return_type, ReturnPdfService::TYPES) => 'Only a paid return can be emailed.',
            !$client => 'The client of this return was not found.',
            !$email => 'The client has no valid email address.',
            !$password => 'The client has no usable mobile number to lock the PDF with.',
            default => null,
        };

        return [
            'client_id' => $client->id ?? null,
            'name' => trim((string) ($client->names ?? '')) ?: 'Client',
            'email' => $email,
            'password' => $password,
            'problem' => $problem,
        ];
    }

    /**
     * When a return was last emailed successfully, or null.
     *
     * @param ReturnSummary $return
     */
    public function lastSentAt(ReturnSummary $return): ?string {
        $sentAt = EmailLog::where('entity_type', 'return')->where('entity_id', $return->id)->where('status', 'sent')->max('sent_at');

        return $sentAt ? (string) $sentAt : null;
    }

    /**
     * The last 4 digits of the client's first mobile number, or null when there is no usable number.
     *
     * @param string|null $mobile may hold several numbers separated by / , or ;
     */
    public function password(?string $mobile): ?string {
        $digits = preg_replace('/\D/', '', preg_split('#[/,;]#', (string) $mobile)[0]);

        return strlen($digits) >= 9 ? substr($digits, -4) : null;
    }

    /**
     * Record in the email log a return that could not be sent.
     *
     * @param ReturnSummary $return
     * @param string $reason
     * @param int|null $sentBy
     */
    protected function logNotSent(ReturnSummary $return, string $reason, ?int $sentBy): void {
        $recipient = $this->recipient($return);

        EmailLog::create([
            'type' => 'return',
            'recipient_type' => 'landlord',
            'recipient_id' => $recipient['client_id'],
            'recipient_name' => $recipient['name'],
            'recipient_email' => $recipient['email'] ?? '',
            'subject' => 'Return ' . $return->return_code . ' not sent',
            'body' => '',
            'has_attachment' => false,
            'status' => 'failed',
            'error' => $reason,
            'entity_type' => 'return',
            'entity_id' => $return->id,
            'sent_by' => $sentBy,
            'sent_at' => now(),
        ]);
    }
}
