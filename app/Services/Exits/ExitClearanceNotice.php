<?php

namespace App\Services\Exits;

use App\Jobs\SendExitClearanceNotice;
use App\Mail\StaffExitClearanceNoticeMail;
use App\Models\EmployeeTermination;
use App\Models\EmployeeTerminationEvent;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * The notice to clear, for a way of leaving that sends one (Absconded; HR can switch it on for any way under Ways of leaving).
 *
 * A person who stops coming to work is told in writing to come and clear with the company within 14 days. The days count from the day the
 * notice goes out. It is emailed (to their personal and official addresses) when the exit is started; where there is no address, or the email
 * did not reach them, HR records that the notice was given another way (a call, a visit, a message) with the day it was given. Either way the
 * exit keeps who gave it, when and how, and the last day the person has to clear.
 *
 * What it changes in the exit: while the days run the clearance is not forced; once they are over HR may record the company assets as
 * "Not returned" and the handover as "Not done", which is the only way an exit can be cleared without the person clearing. HR is told in the bell
 * a few days before the days end and once they have ended. The wording of the email is HR's own first draft.
 */
final class ExitClearanceNotice
{
    public const EMAIL = 'email';
    public const OTHER = 'other';

    public const SENDING = 'sending';
    public const SENT = 'sent';
    public const FAILED = 'failed';

    private const MIN_TEXT = 5;

    public function days(): int
    {
        return max(1, (int) config('exits.clearance_notice_days', 14));
    }

    /** Whether this exit's way of leaving sends a notice to clear. */
    public function appliesTo(EmployeeTermination $exit): bool
    {
        return ExitTypes::sendsClearanceNotice($exit->termination_reason_id);
    }

    /**
     * The email addresses the notice goes to: the personal one first (someone who has stopped coming to work is likelier to read it), then the
     * official one. Only addresses that look valid, each once.
     *
     * @return string[]
     */
    public function addresses(?Staff $staff): array
    {
        $out = [];
        foreach ([$staff?->personal_email, $staff?->email_address] as $address) {
            $address = trim((string) $address);
            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL) && !in_array(mb_strtolower($address), array_map('mb_strtolower', $out), true)) {
                $out[] = $address;
            }
        }

        return $out;
    }

    /**
     * Where the notice stands, for the exit page. Null when this way of leaving does not send one.
     *
     * @return array{status: string, via: ?string, to: string[], note: ?string, sent_on: ?CarbonImmutable, due: ?CarbonImmutable, days_left: ?int, lapsed: bool, days: int, addresses: string[], can_email: bool}|null
     *         status is none, sending, sent or failed; lapsed: the days are over (the person did not clear in time)
     */
    public function summary(EmployeeTermination $exit, ?CarbonInterface $today = null): ?array
    {
        if (!$this->appliesTo($exit)) {
            return null;
        }
        $today = CarbonImmutable::instance($today ?? CarbonImmutable::today())->startOfDay();
        $status = $exit->clearance_notice_status ?: 'none';
        $due = $exit->clearance_notice_due ? CarbonImmutable::parse($exit->clearance_notice_due->toDateString()) : null;
        $given = $status === self::SENT && $due !== null;
        $lapsed = $given && $today->gt($due);
        $addresses = $this->addresses($exit->staff);

        return [
            'status' => $status,
            'via' => $exit->clearance_notice_via,
            'to' => array_values((array) $exit->clearance_notice_to),
            'note' => $exit->clearance_notice_note,
            'sent_on' => $exit->clearance_notice_sent_at ? CarbonImmutable::parse($exit->clearance_notice_sent_at->toDateString()) : null,
            'due' => $due,
            'days_left' => $given && !$lapsed ? (int) $today->diffInDays($due) : null,
            'lapsed' => $lapsed,
            'days' => $this->days(),
            'addresses' => $addresses,
            // Emailing is offered unless the notice was already given another way (record a new notice to replace that one)
            'can_email' => $addresses !== [] && !($status === self::SENT && $exit->clearance_notice_via === self::OTHER),
        ];
    }

    /** What HR should do about the clearance of this exit, in a sentence; null when its way of leaving sends no notice. */
    public function nextStep(EmployeeTermination $exit, ?CarbonInterface $today = null): ?string
    {
        $notice = $this->summary($exit, $today);
        if ($notice === null) {
            return null;
        }
        $name = $exit->staff?->full_names ?? 'The person';

        return match (true) {
            $notice['status'] === 'none' => "Give {$name} the notice to clear ({$notice['days']} days), then record the clearance.",
            $notice['status'] === self::SENDING => "The notice to clear is being emailed. {$name} has {$notice['days']} days from when it goes out to clear.",
            $notice['status'] === self::FAILED => 'The notice to clear could not be emailed. Check the address and send it again, or record that it was given another way.',
            $notice['lapsed'] => "The {$notice['days']} days ended on {$notice['due']->format('d M Y')}. Record the clearance: if {$name} did not clear, the assets can now be marked Not returned and the handover Not done.",
            default => "{$name} has until {$notice['due']->format('d M Y')} to clear. Record the clearance when they do, or after that date if they do not.",
        };
    }

    /** A sentence for the page that started or changed the exit, saying what happened about the notice ('' when its way sends none). */
    public function startedNote(EmployeeTermination $exit): string
    {
        if (!$this->appliesTo($exit)) {
            return '';
        }
        $exit = $exit->fresh(['staff']) ?? $exit;
        $name = $exit->staff?->full_names ?? 'The person';
        $to = implode(', ', (array) $exit->clearance_notice_to);

        return match ($exit->clearance_notice_status) {
            self::SENT => " A notice to clear was emailed to {$to}. {$name} has until " . ($exit->clearance_notice_due?->format('d M Y') ?? 'the end of the notice') . ' to clear.',
            self::SENDING => " A notice to clear is being emailed to {$to}. The {$this->days()} days to clear start when it goes out.",
            self::FAILED => ' The notice to clear could not be emailed. Check the address and send it again, or record that it was given another way.',
            default => $this->addresses($exit->staff) ? '' : " {$name} has no email address on their staff record, so no notice was emailed. Record how the notice to clear was given, under Clearance.",
        };
    }

    // ── giving the notice ─────────────────────────────────────────────────

    /**
     * Called when an exit is started or its way of leaving changed: a way that sends a notice, with none sent yet, emails it if there is an
     * address. With no address nothing happens here; HR records how the notice was given.
     */
    public function sendOnStart(EmployeeTermination $exit, ?int $userId): EmployeeTermination
    {
        if (!$exit->isOpen() || !$this->appliesTo($exit) || $exit->clearance_notice_status !== null) {
            return $exit;
        }
        $exit->loadMissing('staff');
        if ($this->addresses($exit->staff) === []) {
            return $exit;
        }

        $this->queue($exit, $userId);

        return $exit->fresh(['staff']);
    }

    /**
     * HR sends the notice by email (or sends it again to the same addresses; the days to clear keep counting from the first time it went out).
     *
     * @throws ValidationException
     */
    public function send(EmployeeTermination $exit, ?int $userId): EmployeeTermination
    {
        $this->assertCanGive($exit);
        $exit->loadMissing('staff');
        $name = $exit->staff?->full_names ?? 'The person';
        if ($exit->clearance_notice_status === self::SENT && $exit->clearance_notice_via === self::OTHER) {
            throw ValidationException::withMessages(['notice' => ['The notice was already given another way. To give it again, record the new notice instead.']]);
        }
        if ($this->addresses($exit->staff) === []) {
            throw ValidationException::withMessages(['notice' => ["{$name} has no valid email address on their staff record. Add one there, or record that the notice was given another way."]]);
        }

        $this->queue($exit, $userId);

        return $exit->fresh(['staff']);
    }

    /**
     * HR gives the notice another way (a call, a visit, a message) and records it. The days to clear count from the day it was given. When a
     * notice was already given, this one replaces it and the days start again from the new day.
     *
     * @param  array{given_on?: mixed, how?: mixed}  $input
     *
     * @throws ValidationException
     */
    public function recordGiven(EmployeeTermination $exit, array $input, ?int $userId, ?CarbonInterface $today = null): EmployeeTermination
    {
        $this->assertCanGive($exit);
        $today = CarbonImmutable::instance($today ?? CarbonImmutable::today())->startOfDay();
        $errors = [];

        $raw = trim((string) ($input['given_on'] ?? ''));
        $day = null;
        if ($raw === '') {
            $errors['given_on'] = 'Enter the day the notice was given.';
        } else {
            try {
                $day = CarbonImmutable::createFromFormat('!Y-m-d', $raw) ?: null;
            } catch (\Throwable) {
                $day = null;
            }
            if ($day === null || $day->format('Y-m-d') !== $raw) {
                $errors['given_on'] = 'Enter the day as a date.';
                $day = null;
            } elseif ($day->gt($today)) {
                $errors['given_on'] = 'The notice cannot have been given in the future.';
            }
        }
        $how = trim((string) ($input['how'] ?? ''));
        if (mb_strlen($how) < self::MIN_TEXT) {
            $errors['how'] = 'Say how the notice was given, for example "Phoned on his personal number and told his brother" or "Delivered to his home address".';
        } elseif (mb_strlen($how) > 1000) {
            $errors['how'] = 'Keep it under 1000 characters.';
        }
        if ($errors) {
            throw ValidationException::withMessages(array_map(fn ($message) => [$message], $errors));
        }

        $due = $day->addDays($this->days());

        return DB::transaction(function () use ($exit, $day, $due, $how, $userId) {
            $exit = EmployeeTermination::with('staff')->lockForUpdate()->findOrFail($exit->id);
            $this->assertCanGive($exit);
            $earlier = $exit->clearance_notice_status === self::SENT && $exit->clearance_notice_due
                ? ($exit->clearance_notice_via === self::EMAIL ? 'emailed' : 'given another way') . ' on ' . $exit->clearance_notice_sent_at?->format('d M Y') : null;

            $exit->fill([
                'clearance_notice_via' => self::OTHER, 'clearance_notice_status' => self::SENT, 'clearance_notice_to' => null, 'clearance_notice_note' => $how,
                'clearance_notice_sent_at' => $day, 'clearance_notice_due' => $due->toDateString(), 'clearance_notice_by' => $userId,
                'clearance_notice_reminded_at' => null, 'clearance_notice_lapsed_at' => null,
            ])->save();

            app(StaffExits::class)->record($exit, EmployeeTerminationEvent::NOTICE_GIVEN,
                'The notice to clear was given another way on ' . $day->format('d M Y') . ': ' . rtrim($how, " .\t\n\r") . '. ' . $this->hasUntil($exit) . $due->format('d M Y') . ' to clear.'
                    . ($earlier ? " This replaces the notice {$earlier}." : ''),
                ['via' => self::OTHER, 'given_on' => $day->toDateString(), 'due' => $due->toDateString(), 'how' => $how], $userId);

            return $exit->fresh(['staff']);
        });
    }

    /** Mark the notice as being sent and hand the email to the queue. */
    private function queue(EmployeeTermination $exit, ?int $userId): void
    {
        $addresses = $this->addresses($exit->staff);
        DB::transaction(function () use ($exit, $addresses, $userId) {
            $locked = EmployeeTermination::lockForUpdate()->findOrFail($exit->id);
            // The days keep counting from the first time it went out: a notice sent again leaves its day and deadline as they were
            $locked->fill([
                'clearance_notice_via' => self::EMAIL, 'clearance_notice_status' => self::SENDING, 'clearance_notice_to' => $addresses,
                'clearance_notice_note' => null, 'clearance_notice_by' => $userId,
            ])->save();
        });

        try {
            SendExitClearanceNotice::dispatch($exit->id);
        } catch (\Throwable $e) {
            // On the sync queue the job has already marked itself failed; this covers a queue that could not take it at all
            Log::warning('Exit clearance notice could not be queued for exit ' . $exit->id . ': ' . get_class($e));
            $this->failed($exit->id, $e);
        }
    }

    /** The email goes out. Called by the queued job; does nothing if the exit moved on (cancelled, completed, notice replaced) in the meantime. */
    public function deliver(int $exitId): void
    {
        $exit = EmployeeTermination::with('staff')->find($exitId);
        if (!$exit || !$exit->isOpen() || $exit->clearance_notice_status !== self::SENDING || $exit->clearance_notice_via !== self::EMAIL) {
            return;
        }
        $to = array_values(array_filter((array) $exit->clearance_notice_to));
        if ($to === []) {
            $this->failed($exitId, null);

            return;
        }

        $today = CarbonImmutable::today();
        $again = $exit->clearance_notice_sent_at !== null && $exit->clearance_notice_due !== null;
        $due = $again ? CarbonImmutable::parse($exit->clearance_notice_due->toDateString()) : $today->addDays($this->days());
        $last = $exit->last_working_day ? CarbonImmutable::parse($exit->last_working_day->toDateString()) : null;

        Mail::to($to)->send(new StaffExitClearanceNoticeMail(
            (string) ($exit->staff?->full_names ?? 'Sir/Madam'), $last && $last->lte($today) ? $last : null, $due, $this->days(),
            trim((string) config('exits.clearance_notice_contact')) ?: null,
        ));

        $exit->forceFill([
            'clearance_notice_status' => self::SENT, 'clearance_notice_sent_at' => $again ? $exit->clearance_notice_sent_at : now(),
            'clearance_notice_due' => $due->toDateString(),
        ])->save();

        app(StaffExits::class)->record($exit, EmployeeTerminationEvent::NOTICE_SENT,
            'The notice to clear was emailed ' . ($again ? 'again ' : '') . 'to ' . implode(', ', $to) . '. '
                . ($again ? 'The deadline stays ' : $this->hasUntil($exit)) . $due->format('d M Y') . ($again ? '.' : ' to clear.'),
            ['via' => self::EMAIL, 'to' => $to, 'due' => $due->toDateString()], $exit->clearance_notice_by);
    }

    /** Every attempt to email the notice failed (or it could not be queued): HR is told, and can fix the address and send it again. */
    public function failed(int $exitId, ?\Throwable $exception): void
    {
        $exit = EmployeeTermination::with('staff')->find($exitId);
        if (!$exit || $exit->clearance_notice_status !== self::SENDING) {
            return;
        }
        $to = implode(', ', (array) $exit->clearance_notice_to);
        $before = $exit->clearance_notice_sent_at !== null && $exit->clearance_notice_due !== null; // an earlier email did go out, and its deadline stands

        $exit->forceFill(['clearance_notice_status' => $before ? self::SENT : self::FAILED])->save();
        Log::error('Exit clearance notice delivery failed.', ['exit_id' => $exitId, 'exception' => $exception ? get_class($exception) : null]);

        $steps = app(StaffExits::class);
        $steps->record($exit, EmployeeTerminationEvent::NOTICE_FAILED,
            "The notice to clear could not be emailed to {$to}." . ($before ? ' The earlier notice and its deadline stand.' : ' Check the address and send it again, or record that it was given another way.'),
            ['to' => (array) $exit->clearance_notice_to], $exit->clearance_notice_by);
        $steps->tell($steps->usersWithRoles(config('exits.hr_roles', [])), $exit, 'StaffExitNoticeFailed',
            'Notice to clear not sent: ' . ($exit->staff?->full_names ?? 'a staff member'),
            "The email to {$to} could not be sent. Open the exit to send it again or to record that it was given another way.");
    }

    // ── what the days allow ───────────────────────────────────────────────

    /**
     * Whether the clearance answers HR typed are allowed. "Not returned" and "Not done" can only be recorded once the person was given the
     * notice and its days are over; an answer already saved stays as it is.
     *
     * @return array<string, string> field => message
     */
    public function outcomeErrors(EmployeeTermination $exit, ?string $assets, ?string $handover, ?CarbonInterface $today = null): array
    {
        $errors = [];
        $summary = null;
        $labels = ['assets_status' => ['not_returned', 'Not returned', $assets], 'handover_status' => ['not_done', 'Not done', $handover]];
        foreach ($labels as $field => [$value, $label, $given]) {
            if ($given !== $value || $exit->{$field} === $value) {
                continue;
            }
            $summary ??= $this->summary($exit, $today) ?? false;
            $name = $exit->staff?->full_names ?? 'The person';
            if ($summary === false) {
                $errors[$field] = "'{$label}' can only be recorded for a way of leaving that sends a notice to clear, such as Absconded.";
            } elseif ($summary['status'] !== self::SENT) {
                $errors[$field] = "Give {$name} the notice to clear first. '{$label}' can be recorded once its {$summary['days']} days have ended.";
            } elseif (!$summary['lapsed']) {
                $errors[$field] = "{$name} has until {$summary['due']->format('d M Y')} to clear. '{$label}' can be recorded after that date.";
            }
        }

        return $errors;
    }

    /**
     * Run each morning: tell HR once when the days to clear are nearly over (a few days before) and once when they are over and the person
     * still has not cleared. Bell only.
     *
     * @return array{soon: int, over: int}
     */
    public function remind(?CarbonInterface $today = null, bool $dryRun = false): array
    {
        $result = ['soon' => 0, 'over' => 0];
        if (!Schema::hasColumn('hr_employment_termination', 'clearance_notice_status')) {
            return $result;
        }
        $today = CarbonImmutable::instance($today ?? CarbonImmutable::today())->startOfDay();
        $ahead = max(0, (int) config('exits.clearance_notice_remind_days', 3));
        $steps = app(StaffExits::class);
        $hr = null;

        $exits = EmployeeTermination::with('staff')->where('exit_status', EmployeeTermination::OPEN)->where('clearance_notice_status', self::SENT)
            ->whereNotNull('clearance_notice_due')->orderBy('id')->get();
        foreach ($exits as $exit) {
            if (!$this->appliesTo($exit) || $exit->clearanceDone()) {
                continue;
            }
            $due = CarbonImmutable::parse($exit->clearance_notice_due->toDateString());
            $name = $exit->staff?->full_names ?? 'A staff member';

            if ($today->gt($due)) {
                if ($exit->clearance_notice_lapsed_at !== null) {
                    continue;
                }
                $result['over']++;
                if (!$dryRun) {
                    $steps->tell($hr ??= $steps->usersWithRoles(config('exits.hr_roles', [])), $exit, 'StaffExitNoticeEnded', "Notice to clear has ended: {$name}",
                        "The {$this->days()} days given to {$name} ended on {$due->format('d M Y')} and the clearance is not done. If they did not clear, record the company assets as Not returned and the handover as Not done.");
                    $exit->forceFill(['clearance_notice_lapsed_at' => now()])->save();
                }
            } elseif ($exit->clearance_notice_reminded_at === null && (int) $today->diffInDays($due) <= $ahead) {
                $result['soon']++;
                if (!$dryRun) {
                    $left = (int) $today->diffInDays($due);
                    $steps->tell($hr ??= $steps->usersWithRoles(config('exits.hr_roles', [])), $exit, 'StaffExitNoticeEnding', "Notice to clear ends soon: {$name}",
                        "{$name} has until {$due->format('d M Y')} to clear (" . ($left === 0 ? 'today is the last day' : "in {$left} " . ($left === 1 ? 'day' : 'days')) . '). The clearance is not done yet.');
                    $exit->forceFill(['clearance_notice_reminded_at' => now()])->save();
                }
            }
        }

        return $result;
    }

    /** "Person Name has until " (or "They have until " when the name is not known), for the sentence that gives the last day to clear. */
    private function hasUntil(EmployeeTermination $exit): string
    {
        return $exit->staff ? $exit->staff->full_names . ' has until ' : 'They have until ';
    }

    private function assertCanGive(EmployeeTermination $exit): void
    {
        if (!$exit->isOpen()) {
            throw ValidationException::withMessages(['notice' => [$exit->isCompleted() ? 'This exit is completed. Reopen it first to change it.' : 'This exit was cancelled.']]);
        }
        if (!$this->appliesTo($exit)) {
            throw ValidationException::withMessages(['notice' => ['This way of leaving does not send a notice to clear. It can be switched on under Ways of leaving.']]);
        }
    }
}
