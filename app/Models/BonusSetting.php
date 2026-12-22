<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * The bonus rules HR can change without a developer: what share of basic pay each performance level earns, and the most one bonus may be.
 * Nothing is set at first. A level with no share set cannot be used for a bonus, and with no cap there is no limit. A database that has not
 * been given the table yet behaves the same way.
 */
class BonusSetting extends Model
{
    /** The most one bonus may be, as a percent of basic pay. Blank means no cap. */
    public const MAX_PERCENT = 'max_percent_of_basic';

    /** The terms a new contract's gratuity starts with, for HR to change. They only fill the contract form in; each contract keeps its own. */
    public const GRATUITY_BASIS = 'gratuity_default_basis';

    public const GRATUITY_RATE = 'gratuity_default_rate';

    /** Until HR changes them: a percentage of the basic pay earned during the contract, at 25%. A starting point, not a rule. */
    public const GRATUITY_DEFAULTS = ['basis' => 'percent', 'rate' => 25.0];

    private const LEVEL_PREFIX = 'percent_';

    protected $table = 'sys_hr_bonus_settings';

    protected $fillable = ['key', 'value'];

    private static function stored(string $key): ?string
    {
        if (!Schema::hasTable('sys_hr_bonus_settings')) {
            return null;
        }
        $value = static::query()->where('key', $key)->value('value');

        return $value === null || $value === '' ? null : (string) $value;
    }

    /** The share of basic pay a performance level earns (for example 'good'), or null when HR has not set one. */
    public static function levelPercent(string $levelKey): ?float
    {
        return self::percent(self::stored(self::LEVEL_PREFIX . $levelKey));
    }

    /** The most one bonus may be as a percent of basic pay, or null for no cap. */
    public static function maxPercent(): ?float
    {
        return self::percent(self::stored(self::MAX_PERCENT));
    }

    /** What the settings screen shows: the share for each given level key (null where none is set), and the cap. */
    public static function current(array $levelKeys): array
    {
        $levels = [];
        foreach ($levelKeys as $key) {
            $levels[$key] = self::levelPercent($key);
        }

        return ['levels' => $levels, 'max_percent' => self::maxPercent()];
    }

    /** The gratuity terms a new contract starts with: percent (of basic pay earned) or days (of basic pay for each year served), and the rate. */
    public static function gratuityDefaults(): array
    {
        $basis = self::stored(self::GRATUITY_BASIS);
        $rate = self::stored(self::GRATUITY_RATE);

        return [
            'basis' => in_array($basis, ['percent', 'days'], true) ? $basis : self::GRATUITY_DEFAULTS['basis'],
            'rate' => $rate !== null && is_numeric($rate) && (float) $rate > 0 && (float) $rate <= 100 ? round((float) $rate, 2) : self::GRATUITY_DEFAULTS['rate'],
        ];
    }

    public static function putLevelPercent(string $levelKey, string|int|float|null $value): void
    {
        static::put(self::LEVEL_PREFIX . $levelKey, $value);
    }

    /** Save one setting; null or an empty value clears it. */
    public static function put(string $key, string|int|float|null $value): void
    {
        $stored = $value === null || $value === '' ? null : (string) $value;
        static::query()->updateOrCreate(['key' => $key], ['value' => $stored]);
    }

    /** A percent above 0 and up to 500, or null when blank or out of range. */
    private static function percent(?string $value): ?float
    {
        return $value !== null && is_numeric($value) && (float) $value > 0 && (float) $value <= 500 ? round((float) $value, 2) : null;
    }
}
