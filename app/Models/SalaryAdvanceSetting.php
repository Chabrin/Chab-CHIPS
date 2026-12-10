<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * The few salary advance rules HR can change without a developer. A missing or unreadable value falls back to its default, so a database
 * that has not been given the table yet still behaves as the agreed design says.
 */
class SalaryAdvanceSetting extends Model
{
    /** The day of the month advances open (from this day until that month's payroll is processed). */
    public const OPEN_DAY = 'open_day';

    /** The most the deductions for the month may be, as a percent of basic pay. Blank means exactly two-thirds. */
    public const DEDUCTION_PERCENT = 'deduction_percent_of_basic';

    /** Whether staff can ask for an emergency advance (an early date, over the company limit, a second one, or after payroll). */
    public const EMERGENCIES = 'emergencies_enabled';

    /** The most one advance may be, as a percent of basic pay, on top of the legal limits. Blank means no extra cap. */
    public const MAX_PERCENT = 'max_percent_of_basic';

    /** Whether staff still on probation can ask for an advance. */
    public const PROBATION = 'probation_eligible';

    public const DEFAULTS = [
        self::OPEN_DAY => 15,
        self::DEDUCTION_PERCENT => null,
        self::EMERGENCIES => true,
        self::MAX_PERCENT => null,
        self::PROBATION => false,
    ];

    protected $table = 'sys_hr_salary_advance_settings';

    protected $fillable = ['key', 'value'];

    /** The raw stored value, or null when nothing is stored (or the table does not exist yet). */
    private static function stored(string $key): ?string
    {
        if (!Schema::hasTable('sys_hr_salary_advance_settings')) {
            return null;
        }
        $value = static::query()->where('key', $key)->value('value');

        return $value === null || $value === '' ? null : (string) $value;
    }

    /** The day advances open: 1 to 28, so every month has it. */
    public static function openDay(): int
    {
        $value = self::stored(self::OPEN_DAY);

        return $value !== null && ctype_digit($value) && (int) $value >= 1 && (int) $value <= 28 ? (int) $value : self::DEFAULTS[self::OPEN_DAY];
    }

    /** Percent of basic the month's deductions may reach, or null for exactly two-thirds. */
    public static function deductionPercent(): ?float
    {
        return self::percent(self::stored(self::DEDUCTION_PERCENT));
    }

    /** Percent of basic one advance may be, or null for no extra cap. */
    public static function maxPercentOfBasic(): ?float
    {
        return self::percent(self::stored(self::MAX_PERCENT));
    }

    public static function emergenciesEnabled(): bool
    {
        $value = self::stored(self::EMERGENCIES);

        return $value === null ? self::DEFAULTS[self::EMERGENCIES] : $value === '1';
    }

    public static function probationEligible(): bool
    {
        $value = self::stored(self::PROBATION);

        return $value === null ? self::DEFAULTS[self::PROBATION] : $value === '1';
    }

    /** What the settings screen shows: every setting with its current value (null where the default applies). */
    public static function current(): array
    {
        return [
            self::OPEN_DAY => self::openDay(),
            self::DEDUCTION_PERCENT => self::deductionPercent(),
            self::EMERGENCIES => self::emergenciesEnabled(),
            self::MAX_PERCENT => self::maxPercentOfBasic(),
            self::PROBATION => self::probationEligible(),
        ];
    }

    /** Save one setting; null or an empty value goes back to the default. */
    public static function put(string $key, string|int|float|bool|null $value): void
    {
        $stored = is_bool($value) ? ($value ? '1' : '0') : ($value === null || $value === '' ? null : (string) $value);
        static::query()->updateOrCreate(['key' => $key], ['value' => $stored]);
    }

    /** A percent from 1 to 100, or null when blank or out of range. */
    private static function percent(?string $value): ?float
    {
        return $value !== null && is_numeric($value) && (float) $value >= 1 && (float) $value <= 100 ? round((float) $value, 2) : null;
    }
}
