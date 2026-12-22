<?php

namespace App\Services\Risk;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * The numbers each metric is judged against: the document's own, unless HR or the Directors changed them. Every change is kept with who made
 * it, when, and from what to what. Setting a metric back to the document's numbers removes the change.
 */
class RiskTargets
{
    public const FIELDS = ['green_low', 'green_high', 'red_low', 'red_high', 'team_red_high'];

    private ?Collection $rows = null;

    /** The document's numbers for a metric, with every field present (null where there is none). */
    public function defaults(string $key): array
    {
        $definition = RiskMetricDefinitions::get($key);

        return array_merge(array_fill_keys(self::FIELDS, null), array_map(fn ($v) => $v === null ? null : (float) $v, $definition['targets'] ?? []));
    }

    /** What a metric is judged against now. */
    public function effective(string $key): array
    {
        $row = $this->rows()->get($key);
        if (!$row) {
            return $this->defaults($key);
        }
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = $row->{$field} !== null ? (float) $row->{$field} : null;
        }

        return $values;
    }

    public function isCustom(string $key): bool
    {
        return $this->rows()->has($key);
    }

    /** The fields that can be changed for a metric, by how it is judged. */
    public function editableFields(string $key): array
    {
        $fields = RiskMetricDefinitions::SHAPE_FIELDS[RiskMetricDefinitions::get($key)['shape'] ?? 'info'] ?? [];
        if ($key === 'turnover') {
            $fields['team_red_high'] = 'Red when any team is over';
        }

        return $fields;
    }

    /**
     * Save new numbers for a metric. Blank means no number. Returns how many fields changed.
     *
     * @param  array<string, mixed>  $input
     */
    public function save(string $key, array $input, ?int $userId): int
    {
        $definition = RiskMetricDefinitions::get($key);
        if (!$definition || !$this->editableFields($key)) {
            throw ValidationException::withMessages(['metric' => ['This metric has no numbers to change.']]);
        }

        $old = $this->effective($key);
        $new = $old;
        foreach (array_keys($this->editableFields($key)) as $field) {
            $raw = trim((string) ($input[$field] ?? ''));
            if ($raw === '') {
                $new[$field] = null;

                continue;
            }
            if (!is_numeric($raw) || (float) $raw < 0) {
                throw ValidationException::withMessages([$field => ['Enter a number, zero or more.']]);
            }
            $new[$field] = round((float) $raw, 4);
        }
        $this->assertSensible($definition['shape'], $new);

        $changed = collect(self::FIELDS)->filter(fn ($field) => !$this->same($old[$field], $new[$field]))->values();
        if ($changed->isEmpty()) {
            return 0;
        }

        DB::transaction(function () use ($key, $new, $old, $changed, $userId) {
            $isDefault = collect(self::FIELDS)->every(fn ($field) => $this->same($new[$field], $this->defaults($key)[$field]));
            if ($isDefault) {
                DB::table('risk_metric_targets')->where('metric_key', $key)->delete();
            } else {
                DB::table('risk_metric_targets')->updateOrInsert(['metric_key' => $key], $new + ['updated_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach ($changed as $field) {
                DB::table('risk_target_changes')->insert([
                    'metric_key' => $key, 'field' => $field, 'old_value' => $old[$field] === null ? null : (string) $old[$field],
                    'new_value' => $new[$field] === null ? null : (string) $new[$field], 'changed_by' => $userId, 'created_at' => now(),
                ]);
            }
        });
        $this->rows = null;

        return $changed->count();
    }

    /** Go back to the document's numbers. */
    public function reset(string $key, ?int $userId): int
    {
        $defaults = $this->defaults($key);

        return $this->save($key, $defaults, $userId);
    }

    /** @return Collection<int, object> newest first */
    public function history(int $limit = 40): Collection
    {
        if (!Schema::hasTable('risk_target_changes')) {
            return collect();
        }

        return DB::table('risk_target_changes as c')->leftJoin('josya_users as u', 'u.id', '=', 'c.changed_by')
            ->orderByDesc('c.id')->limit($limit)->get(['c.*', 'u.name as user_name'])
            ->map(function ($row) {
                $row->created_at = $row->created_at ? CarbonImmutable::parse($row->created_at) : null;

                return $row;
            });
    }

    /**
     * Green, amber or red for a figure, by how the metric is judged. The comparisons are strict, as the document writes them ("under 15%",
     * "over 85%"), so a figure exactly on a limit is amber.
     */
    public static function status(string $shape, float $value, array $target, ?CarbonImmutable $on = null): string
    {
        return match ($shape) {
            'lower' => match (true) {
                $target['red_high'] !== null && $value > $target['red_high'] => 'red',
                $target['green_high'] !== null && $value < $target['green_high'] => 'green',
                default => 'amber',
            },
            'higher' => match (true) {
                $target['red_low'] !== null && $value < $target['red_low'] => 'red',
                $target['green_low'] !== null && $value > $target['green_low'] => 'green',
                default => 'amber',
            },
            'band' => match (true) {
                ($target['red_low'] !== null && $value < $target['red_low']) || ($target['red_high'] !== null && $value > $target['red_high']) => 'red',
                ($target['green_low'] === null || $value >= $target['green_low']) && ($target['green_high'] === null || $value <= $target['green_high']) => 'green',
                default => 'amber',
            },
            'change' => $target['green_high'] === null || abs($value) <= $target['green_high'] ? 'green' : 'red',
            'season' => self::seasonStatus($value, $target, $on ?? CarbonImmutable::today()),
            default => 'info',
        };
    }

    /**
     * Annual leave: over the top limit is red; from 30 Sep it should not be under the floor (red, and it stays red for the rest of the
     * year, so missing both dates never looks milder); from 30 Nov it should also have reached the target (amber until it has); earlier, no rule.
     */
    private static function seasonStatus(float $value, array $target, CarbonImmutable $on): string
    {
        if ($target['red_high'] !== null && $value > $target['red_high']) {
            return 'red';
        }
        $afterNovember = $on->month === 12 || ($on->month === 11 && $on->day >= 30);
        $afterSeptember = $on->month >= 10 || ($on->month === 9 && $on->day >= 30);
        if (!$afterSeptember) {
            return 'info';
        }
        if ($target['red_low'] !== null && $value < $target['red_low']) {
            return 'red';
        }

        return $afterNovember && $target['green_low'] !== null && $value < $target['green_low'] ? 'amber' : 'green';
    }

    /** The numbers of a metric in words, for the pages. */
    public function describe(string $key): string
    {
        $definition = RiskMetricDefinitions::get($key);
        $t = $this->effective($key);
        $fmt = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
        $unit = ['percent' => '%', 'years' => ' years', 'days' => ' days'][$definition['unit']] ?? '';

        return match ($definition['shape']) {
            'lower' => implode(', ', array_filter([$t['green_high'] !== null ? 'green under ' . $fmt($t['green_high']) . $unit : null, $t['red_high'] !== null ? 'red over ' . $fmt($t['red_high']) . $unit : null,
                $t['team_red_high'] !== null ? 'red when any team is over ' . $fmt($t['team_red_high']) . $unit : null])),
            'higher' => implode(', ', array_filter([$t['green_low'] !== null ? 'green over ' . $fmt($t['green_low']) . $unit : null, $t['red_low'] !== null ? 'red under ' . $fmt($t['red_low']) . $unit : null])),
            'band' => implode(', ', array_filter([$t['green_low'] !== null && $t['green_high'] !== null ? 'green ' . $fmt($t['green_low']) . ' to ' . $fmt($t['green_high']) . $unit : null,
                $t['red_low'] !== null ? 'red under ' . $fmt($t['red_low']) . $unit : null, $t['red_high'] !== null ? 'red over ' . $fmt($t['red_high']) . $unit : null])),
            'change' => $t['green_high'] !== null ? 'green while the monthly change is within ' . $fmt($t['green_high']) . '%, otherwise red' : 'not judged',
            'season' => implode(', ', array_filter([$t['green_low'] !== null ? 'by 30 Nov green at ' . $fmt($t['green_low']) . '% or more' : null, $t['red_low'] !== null ? 'by 30 Sep red under ' . $fmt($t['red_low']) . '%' : null,
                $t['red_high'] !== null ? 'red over ' . $fmt($t['red_high']) . '%' : null])),
            default => 'not judged: no target number',
        };
    }

    /** The unit written after a number, as the pages show it. */
    private function unitOf(string $key): string
    {
        return ['percent' => '%', 'years' => ' years', 'days' => ' days'][RiskMetricDefinitions::get($key)['unit']] ?? '';
    }

    private function figure(mixed $number): string
    {
        return rtrim(rtrim(number_format((float) $number, 2, '.', ''), '0'), '.');
    }

    /** The red line in a few words, for a card and for the bell: "over 15%". Null when the metric has none. */
    public function redLine(string $key): ?string
    {
        $shape = RiskMetricDefinitions::get($key)['shape'];
        $t = $this->effective($key);
        $unit = $this->unitOf($key);

        return match ($shape) {
            'lower' => $t['red_high'] !== null ? 'over ' . $this->figure($t['red_high']) . $unit : null,
            'higher' => $t['red_low'] !== null ? 'under ' . $this->figure($t['red_low']) . $unit : null,
            'band' => implode(' or ', array_filter([$t['red_low'] !== null ? 'under ' . $this->figure($t['red_low']) . $unit : null, $t['red_high'] !== null ? 'over ' . $this->figure($t['red_high']) . $unit : null])) ?: null,
            'change' => $t['green_high'] !== null ? 'a monthly change over ' . $this->figure($t['green_high']) . '%' : null,
            'season' => implode(' or ', array_filter([$t['red_high'] !== null ? 'over ' . $this->figure($t['red_high']) . '%' : null, $t['red_low'] !== null ? 'under ' . $this->figure($t['red_low']) . '% by 30 Sep' : null])) ?: null,
            default => null,
        };
    }

    /** The target and the red line on one line, for the cards: "Target under 10% · red line over 15%". Null for a metric with no numbers. */
    public function line(string $key): ?string
    {
        $shape = RiskMetricDefinitions::get($key)['shape'];
        $t = $this->effective($key);
        $unit = $this->unitOf($key);
        $red = $this->redLine($key);
        $team = $t['team_red_high'] ?? null;
        $redText = $red !== null ? 'red line ' . $red . ($team !== null ? ' (any team over ' . $this->figure($team) . $unit . ')' : '') : null;

        $target = match ($shape) {
            'lower' => $t['green_high'] !== null ? 'Target under ' . $this->figure($t['green_high']) . $unit : null,
            'higher' => $t['green_low'] !== null ? 'Target over ' . $this->figure($t['green_low']) . $unit : null,
            'band' => $t['green_low'] !== null && $t['green_high'] !== null ? 'Target ' . $this->figure($t['green_low']) . ' to ' . $this->figure($t['green_high']) . $unit : null,
            'change' => $t['green_high'] !== null ? 'Monthly change within ' . $this->figure($t['green_high']) . '%' : null,
            'season' => $t['green_low'] !== null ? 'Target ' . $this->figure($t['green_low']) . '% or more by 30 Nov' : null,
            default => null,
        };
        $line = implode(' · ', array_filter([$target, $shape === 'change' ? null : $redText]));

        return $line !== '' ? $line : null;
    }

    private function rows(): Collection
    {
        if ($this->rows === null) {
            $this->rows = Schema::hasTable('risk_metric_targets') ? DB::table('risk_metric_targets')->get()->keyBy('metric_key') : collect();
        }

        return $this->rows;
    }

    private function same($a, $b): bool
    {
        return ($a === null && $b === null) || ($a !== null && $b !== null && abs((float) $a - (float) $b) < 0.00005);
    }

    /** The limits must make sense together: green on the right side of red. */
    private function assertSensible(string $shape, array $t): void
    {
        $above = fn ($a, $b) => $a !== null && $b !== null && $a > $b;
        $fail = function (string $field, string $message): never {
            throw ValidationException::withMessages([$field => [$message]]);
        };

        if ($shape === 'lower' && $above($t['green_high'], $t['red_high'])) {
            $fail('red_high', 'The red limit cannot be lower than the green one.');
        }
        if ($shape === 'higher' && $above($t['red_low'], $t['green_low'])) {
            $fail('red_low', 'The red limit cannot be higher than the green one.');
        }
        if ($shape === 'season' && $above($t['red_low'], $t['green_low'])) {
            $fail('red_low', 'The September floor cannot be above the November target.');
        }
        if ($shape === 'band') {
            if ($above($t['green_low'], $t['green_high'])) {
                $fail('green_high', 'The green range must run from the lower number to the higher.');
            }
            if ($above($t['red_low'], $t['green_low'])) {
                $fail('red_low', 'Red under must not be above where green starts.');
            }
            if ($above($t['green_high'], $t['red_high'])) {
                $fail('red_high', 'Red over must not be below where green ends.');
            }
        }
    }
}
