<?php

namespace App\Services\Risk;

/**
 * The four ranks of a risk, from HR's note: Low (accept and monitor), Medium (safeguards, tracked regularly), High (an owner, the head of
 * department, and a mitigation plan) and Critical (escalate to the Risk Committee).
 *
 * A measure has a target and a red line (HR's document gives both). On target is Low and past the red line is Critical. The space between them is
 * split at its halfway point: the half nearer the target is Medium, the half nearer the red line is High. A measure with no target number has no
 * rank ("for information"), and one without the data has none either ("needs data").
 */
final class RiskRank
{
    public const LOW = 'low';

    public const MEDIUM = 'medium';

    public const HIGH = 'high';

    public const CRITICAL = 'critical';

    /** Most serious first, which is the order the page shows them in. */
    public const ORDER = [self::CRITICAL, self::HIGH, self::MEDIUM, self::LOW];

    public const LABELS = [self::LOW => 'Low', self::MEDIUM => 'Medium', self::HIGH => 'High', self::CRITICAL => 'Critical'];

    /** The standard risk colours: green, yellow, orange, red. */
    public const COLOURS = [self::LOW => '#2e9d5b', self::MEDIUM => '#f2c200', self::HIGH => '#f08a24', self::CRITICAL => '#d32f2f'];

    /** The text colour that reads on each background. */
    public const TEXT = [self::LOW => '#ffffff', self::MEDIUM => '#3b2f00', self::HIGH => '#ffffff', self::CRITICAL => '#ffffff'];

    /** What to do, in HR's words. */
    public const ACTIONS = [
        self::LOW => 'Accept and monitor.',
        self::MEDIUM => 'Put safeguards in place and track regularly.',
        self::HIGH => 'Assign an owner (the head of department) and a mitigation plan.',
        self::CRITICAL => 'Escalate to the Risk Committee.',
    ];

    /** The traffic-light status a rank comes from, for the places that still keep it (saved months). */
    public const STATUS = [self::LOW => 'green', self::MEDIUM => 'amber', self::HIGH => 'amber', self::CRITICAL => 'red'];

    /** Words for a card that has no rank. */
    public const NO_RANK = ['info' => 'For information', 'grey' => 'Needs data'];

    /**
     * The rank for a status and figure.
     *
     * @param  array<string, ?float>  $target  the effective target numbers (green_low, green_high, red_low, red_high)
     */
    public static function of(string $shape, string $status, float $value, array $target): ?string
    {
        return match ($status) {
            'green' => self::LOW,
            'red' => self::CRITICAL,
            'amber' => self::between($shape, $value, $target),
            default => null,
        };
    }

    /** Between the target and the red line: High in the half nearer the red line, otherwise Medium. */
    private static function between(string $shape, float $value, array $t): string
    {
        $position = match ($shape) {
            'lower' => self::share($value - ($t['green_high'] ?? $value), $t['green_high'] ?? null, $t['red_high'] ?? null, 1),
            'higher', 'season' => self::share(($t['green_low'] ?? $value) - $value, $t['green_low'] ?? null, $t['red_low'] ?? null, -1),
            'band' => match (true) {
                ($t['green_low'] ?? null) !== null && $value < $t['green_low'] => self::share($t['green_low'] - $value, $t['green_low'], $t['red_low'] ?? null, -1),
                ($t['green_high'] ?? null) !== null && $value > $t['green_high'] => self::share($value - $t['green_high'], $t['green_high'], $t['red_high'] ?? null, 1),
                default => null,
            },
            default => null,
        };

        return $position !== null && $position >= 0.5 ? self::HIGH : self::MEDIUM;
    }

    /** How far $moved is of the whole way from the target to the red line (0 at the target, 1 at the line), or null when either limit is missing. */
    private static function share(float $moved, ?float $target, ?float $red, int $direction): ?float
    {
        if ($target === null || $red === null) {
            return null;
        }
        $whole = ($red - $target) * $direction;

        return $whole > 0 ? $moved / $whole : null;
    }
}
