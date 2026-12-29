<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * A way of setting a bonus amount, as listed under "How is the amount set?" on the bonus form. HR keeps the list on the Settings tab of Bonus
 * Requests. A way has a method, which says how the amount is worked out:
 *   typed_amount   the amount is typed each time                      (built in: "A fixed amount")
 *   typed_percent  a share of basic pay, typed each time              (built in: "A share of basic pay")
 *   review         the share set for the level of a performance review (built in)
 *   gratuity       what is owed on a contract with gratuity/service pay (built in)
 *   set_amount     an amount HR has set once                          (added by HR)
 *   set_percent    a share of basic pay HR has set once               (added by HR)
 *   set_days       a number of days of basic pay HR has set once      (added by HR)
 * The built-in ways can be renamed, hidden and moved, never deleted or changed to another method. A database without the table (before the
 * migration) behaves as if only the built-in ways, with their usual names, were there.
 */
class BonusWay extends Model
{
    public const TYPED_AMOUNT = 'typed_amount';
    public const TYPED_PERCENT = 'typed_percent';
    public const REVIEW = 'review';
    public const GRATUITY = 'gratuity';
    public const SET_AMOUNT = 'set_amount';
    public const SET_PERCENT = 'set_percent';
    public const SET_DAYS = 'set_days';

    /** The methods HR can choose for a way they add. */
    public const ADDABLE = [
        self::SET_AMOUNT => 'A set amount',
        self::SET_PERCENT => 'A set share of basic pay',
        self::SET_DAYS => 'A set number of days of basic pay',
        self::TYPED_AMOUNT => 'An amount typed each time',
        self::TYPED_PERCENT => 'A share of basic pay, typed each time',
    ];

    /** What each method does, in words for the Settings tab. */
    public const METHOD_TEXT = [
        self::TYPED_AMOUNT => 'The amount is typed each time',
        self::TYPED_PERCENT => 'A share of basic pay, typed each time',
        self::REVIEW => 'The share set for the level of a performance review (see below)',
        self::GRATUITY => 'What the contract has earned, less what was already paid',
        self::SET_AMOUNT => 'A set amount',
        self::SET_PERCENT => 'A set share of basic pay',
        self::SET_DAYS => 'A set number of days of basic pay',
    ];

    /** The methods that need a value from HR, and what the value is. */
    public const VALUE_UNIT = [self::SET_AMOUNT => 'KES', self::SET_PERCENT => '% of basic pay', self::SET_DAYS => 'days of basic pay'];

    /** The built-in ways, which stand in for the table until it exists: key => [label, method]. */
    public const BUILT_IN = [
        'fixed' => ['A fixed amount', self::TYPED_AMOUNT],
        'percent' => ['A share of basic pay', self::TYPED_PERCENT],
        'review' => ['From a performance review', self::REVIEW],
        'gratuity' => ['Gratuity/service pay owed on the contract', self::GRATUITY],
    ];

    protected $table = 'sys_hr_bonus_ways';

    /** The place in the list is a number shown to HR (1, 2, 3 ... never past 9). It follows the order the ways were added. */
    public const ORDER_MAX = 9;

    protected $fillable = ['key', 'label', 'method', 'value', 'help', 'is_builtin', 'active', 'sort_order'];

    protected $casts = ['value' => 'decimal:2', 'is_builtin' => 'boolean', 'active' => 'boolean', 'sort_order' => 'integer'];

    public static function tableExists(): bool
    {
        return Schema::hasTable('sys_hr_bonus_ways');
    }

    /**
     * Every way, in the order HR put them. Without the table, the built-in ways.
     *
     * @return Collection<int, static>
     */
    public static function catalog(): Collection
    {
        if (self::tableExists()) {
            return static::query()->orderBy('sort_order')->orderBy('id')->get();
        }
        $order = 0;

        return collect(self::BUILT_IN)->map(fn (array $way, string $key) => (new static)->forceFill([
            'key' => $key, 'label' => $way[0], 'method' => $way[1], 'is_builtin' => true, 'active' => true, 'sort_order' => ++$order,
        ]))->values();
    }

    /** The ways that can be chosen on the form now. */
    public static function active(): Collection
    {
        return self::catalog()->filter(fn (self $way) => $way->active)->values();
    }

    public static function forKey(?string $key): ?self
    {
        return $key === null || $key === '' ? null : self::catalog()->first(fn (self $way) => $way->key === $key);
    }

    /** The name a request shows for how its amount was set: the way's name now, or the built-in name when the way is gone. */
    public static function labelOf(?string $key): string
    {
        return self::forKey($key)?->label ?? (self::BUILT_IN[$key][0] ?? (string) $key);
    }

    public function needsValue(): bool
    {
        return isset(self::VALUE_UNIT[$this->method]);
    }

    /** The value in words, for the Settings tab: "KES 5,000", "50% of basic pay", "15 days of basic pay". Null when the way has none. */
    public function valueText(): ?string
    {
        if (!$this->needsValue()) {
            return null;
        }
        if ($this->value === null) {
            return 'not set';
        }
        $number = rtrim(rtrim(number_format((float) $this->value, 2, '.', ','), '0'), '.');

        return match ($this->method) {
            self::SET_AMOUNT => "KES {$number}",
            self::SET_PERCENT => "{$number}% of basic pay",
            default => "{$number} days of basic pay",
        };
    }

    /** Whether any request was asked with this way, so it can be hidden but not deleted. */
    public function isUsed(): bool
    {
        return BonusRequest::query()->where('basis', $this->key)->exists();
    }
}
