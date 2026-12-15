<?php

namespace App\Services\Exits;

/**
 * The ways a staff member can leave. One list for the exit process (stored by number on the termination record) and for Risk and Compliance
 * (stored by key on the staff record, as exit_type).
 *
 * The first three numbers are the ones the termination page always used (1 Retirement, 2 Resignation, 3 Termination), so older records,
 * the Discipline dismissal (3) and anything else that stored them keep their meaning.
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

    /** number => [key on the staff record, label, short explanation, whether notice is expected] */
    private const LIST = [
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
     * The same list by key, for the staff record and Risk and Compliance. Kept in step with LIST (a test checks it); the first six keys are the
     * ones the Exit Dates page has always saved.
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

    /** @return array<int, string> number => label, in the order HR sees them */
    public static function options(): array
    {
        return array_map(fn ($type) => $type[1], self::LIST);
    }

    /** @return array<int, string> number => short explanation */
    public static function hints(): array
    {
        return array_map(fn ($type) => $type[2], self::LIST);
    }

    public static function exists(mixed $number): bool
    {
        return is_numeric($number) && isset(self::LIST[(int) $number]);
    }

    public static function label(mixed $number): string
    {
        return self::exists($number) ? self::LIST[(int) $number][1] : 'Not recorded';
    }

    public static function key(mixed $number): ?string
    {
        return self::exists($number) ? self::LIST[(int) $number][0] : null;
    }

    /** Whether notice is expected before the last working day (not for a summary dismissal, a death, absconding and the like). */
    public static function expectsNotice(mixed $number): bool
    {
        return self::exists($number) && self::LIST[(int) $number][3];
    }

    /** @return int[] the numbers that expect notice, for the form */
    public static function withNotice(): array
    {
        return array_keys(array_filter(self::LIST, fn ($type) => $type[3]));
    }
}
