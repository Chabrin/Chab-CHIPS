<?php

namespace App\Services\Exits;

/**
 * The ways a staff member can leave. One list for the exit process (stored by number on the termination record) and for Risk and Compliance
 * (stored by key on the staff record, as exit_type).
 *
 * The list lives in the database (hr_exit_ways, edited under Employee Termination > Ways of leaving), read through App\Services\Exits\ExitWays,
 * so HR can add its own, rename them, say whether notice is expected and whether supporting documents are compulsory, and switch them off. The
 * first three numbers are the ones the termination page always used (1 Retirement, 2 Resignation, 3 Termination), so older records, the
 * Discipline dismissal (3) and anything else that stored them keep their meaning. Rules in code that hang on a particular way use the constants.
 *
 * A way can also be set to send a notice to clear (Absconded does): the person is emailed to come and clear within 14 days (see ExitClearanceNotice).
 *
 * Until the migration has run the eleven built-in ways below are used as they were, with no document compulsory.
 */
final class ExitTypes
{
    public const RETIREMENT = 1;
    public const RESIGNATION = 2;
    public const TERMINATION = 3;
    public const SUMMARY_DISMISSAL = 4;
    public const REDUNDANCY = 5;
    public const CONTRACT_ENDED = 6;
    public const DEATH = 7;
    public const ABSCONDED = 8;
    public const PROBATION = 9;
    public const MUTUAL_AGREEMENT = 10;
    public const OTHER = 11;

    /** number => [key on the staff record, label, short explanation, whether notice is expected]: the ways that were always built in */
    public const BUILT_IN = [
        self::RETIREMENT => ['retired', 'Retirement', 'Reached retirement age, or retired early.', true],
        self::RESIGNATION => ['resigned', 'Resignation', 'The employee chose to leave.', true],
        self::TERMINATION => ['terminated', 'Termination', 'The company ends employment with notice, for example for poor performance or ill health.', true],
        self::SUMMARY_DISMISSAL => ['summary_dismissal', 'Summary dismissal', 'Gross misconduct: employment ends without notice.', false],
        self::REDUNDANCY => ['redundancy', 'Redundancy', 'The position is no longer needed.', true],
        self::CONTRACT_ENDED => ['contract_end', 'Contract ended', 'A fixed-term contract came to its end and was not renewed.', false],
        self::DEATH => ['died', 'Death', 'The employee passed away.', false],
        self::ABSCONDED => ['absconded', 'Absconded', 'Stopped coming to work without notice.', false],
        self::PROBATION => ['probation_not_confirmed', 'Probation not confirmed', 'Employment ended during or at the end of probation.', true],
        self::MUTUAL_AGREEMENT => ['mutual_agreement', 'Mutual agreement', 'Both sides agreed to end employment on a set date.', false],
        self::OTHER => ['other', 'Other', 'Explain in the reason.', false],
    ];

    /**
     * The built-in ways by key, for the staff record and Risk and Compliance. Kept in step with BUILT_IN (a test checks it); the first six keys
     * are the ones the Exit Dates page has always saved. byKey() adds the ways HR has added.
     */
    public const BY_KEY = [
        'retired' => 'Retirement',
        'resigned' => 'Resignation',
        'terminated' => 'Termination',
        'summary_dismissal' => 'Summary dismissal',
        'redundancy' => 'Redundancy',
        'contract_end' => 'Contract ended',
        'died' => 'Death',
        'absconded' => 'Absconded',
        'probation_not_confirmed' => 'Probation not confirmed',
        'mutual_agreement' => 'Mutual agreement',
        'other' => 'Other',
    ];

    /** The list for this request, read once; it is flushed when HR changes it. */
    public static function ways(): ExitWays
    {
        if (!app()->bound(ExitWays::class)) {
            app()->scoped(ExitWays::class, fn () => new ExitWays());
        }

        return app(ExitWays::class);
    }

    /** @return array<int, string> number => label of the ways that can be chosen now, in the order HR sees them */
    public static function options(): array
    {
        return array_map(fn ($way) => $way['name'], array_filter(self::ways()->all(), fn ($way) => $way['is_active']));
    }

    /** @return array<int, string> number => label of every way, including the ones switched off (for filters and old records) */
    public static function allOptions(): array
    {
        return array_map(fn ($way) => $way['name'], self::ways()->all());
    }

    /** @return array<int, string> number => short explanation */
    public static function hints(): array
    {
        return array_map(fn ($way) => (string) $way['hint'], self::ways()->all());
    }

    /** Whether this number is a way of leaving at all, switched off or not (an old record may hold one that is now off). */
    public static function exists(mixed $number): bool
    {
        return is_numeric($number) && isset(self::ways()->all()[(int) $number]);
    }

    /** Whether this way can be chosen for a new exit: it exists and is switched on. */
    public static function isSelectable(mixed $number): bool
    {
        return self::exists($number) && self::ways()->all()[(int) $number]['is_active'];
    }

    public static function label(mixed $number): string
    {
        return self::exists($number) ? self::ways()->all()[(int) $number]['name'] : 'Not recorded';
    }

    public static function key(mixed $number): ?string
    {
        return self::exists($number) ? self::ways()->all()[(int) $number]['key'] : null;
    }

    /** Whether notice is expected before the last working day (not for a summary dismissal, a death, absconding and the like). */
    public static function expectsNotice(mixed $number): bool
    {
        return self::exists($number) && self::ways()->all()[(int) $number]['expects_notice'];
    }

    /** @return int[] the numbers that expect notice, for the form */
    public static function withNotice(): array
    {
        return array_keys(array_filter(self::ways()->all(), fn ($way) => $way['expects_notice']));
    }

    /** Whether supporting documents are compulsory for this way (a resignation needs its letter). */
    public static function requiresDocuments(mixed $number): bool
    {
        return self::exists($number) && self::ways()->all()[(int) $number]['requires_documents'];
    }

    /** @return int[] the numbers that need supporting documents, for the form */
    public static function withDocuments(): array
    {
        return array_keys(array_filter(self::ways()->all(), fn ($way) => $way['requires_documents']));
    }

    /**
     * Whether an exit with this way sends the person a notice to clear within 14 days (Absconded does). Always false until the migration that
     * adds the notice has run.
     */
    public static function sendsClearanceNotice(mixed $number): bool
    {
        return self::exists($number) && self::ways()->all()[(int) $number]['sends_clearance_notice'];
    }

    /** @return int[] the numbers that send a notice to clear, for the form */
    public static function withClearanceNotice(): array
    {
        return array_keys(array_filter(self::ways()->all(), fn ($way) => $way['sends_clearance_notice']));
    }

    /** @return array<string, string> key on the staff record => label, for every way including HR's own */
    public static function byKey(): array
    {
        $out = [];
        foreach (self::ways()->all() as $way) {
            $out[$way['key']] = $way['name'];
        }

        return $out;
    }
}
