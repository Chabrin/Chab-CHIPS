<?php

namespace App\Services\Risk;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** The dates a scorecard covers: from the first day to the last day, both included. It opens on the calendar year to date. */
final class RiskPeriod
{
    public const PRESETS = [
        'ytd' => 'Year to date',
        'last_month' => 'Last month',
        'this_quarter' => 'This quarter',
        'last_quarter' => 'Last quarter',
        'last_year' => 'Last year',
        'custom' => 'Choose dates',
    ];

    public function __construct(public readonly CarbonImmutable $from, public readonly CarbonImmutable $to, public readonly string $preset = 'custom')
    {
    }

    private static function today(?CarbonInterface $today): CarbonImmutable
    {
        return ($today ? CarbonImmutable::instance($today) : CarbonImmutable::today())->startOfDay();
    }

    public static function yearToDate(?CarbonInterface $today = null): self
    {
        $today = self::today($today);

        return new self($today->startOfYear(), $today, 'ytd');
    }

    /** One whole calendar month, "2026-10". */
    public static function month(string $yearMonth): self
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $yearMonth)->startOfMonth();

        return new self($start, $start->endOfMonth()->startOfDay(), 'custom');
    }

    /** The period a page asks for: a preset, or dates. Anything unreadable falls back to the year to date; the end never goes past today. */
    public static function fromInput(array $input, ?CarbonInterface $today = null): self
    {
        $today = self::today($today);
        $preset = (string) ($input['period'] ?? 'ytd');

        $period = match ($preset) {
            'last_month' => new self($today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()->startOfDay(), 'last_month'),
            'this_quarter' => new self($today->startOfQuarter(), $today, 'this_quarter'),
            'last_quarter' => new self($today->subQuarterNoOverflow()->startOfQuarter(), $today->subQuarterNoOverflow()->endOfQuarter()->startOfDay(), 'last_quarter'),
            'last_year' => new self($today->subYear()->startOfYear(), $today->subYear()->endOfYear()->startOfDay(), 'last_year'),
            'custom' => self::custom($input, $today),
            default => self::yearToDate($today),
        };

        return $period->to->gt($today) ? new self($period->from, $today, $period->preset) : $period;
    }

    private static function custom(array $input, CarbonImmutable $today): self
    {
        try {
            // Strictly Y-m-d: a loose parse would take a letter such as "x" for a time zone and answer with today
            $from = CarbonImmutable::createFromFormat('!Y-m-d', (string) ($input['from'] ?? ''));
            $to = CarbonImmutable::createFromFormat('!Y-m-d', (string) ($input['to'] ?? ''));
        } catch (\Throwable) {
            return self::yearToDate($today);
        }

        return !$from || !$to || $to->lt($from) ? self::yearToDate($today) : new self($from, $to, 'custom');
    }

    /** Days covered, counting both ends. */
    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    /** What a part-year figure is multiplied by to be read as a year (1 for a year or more). */
    public function annualFactor(): float
    {
        return $this->days() >= 365 ? 1.0 : 365 / $this->days();
    }

    public function label(): string
    {
        return $this->from->format('d M Y') . ' to ' . $this->to->format('d M Y');
    }

    /** "2026-10" when the period is exactly one calendar month, otherwise null. */
    public function monthKey(): ?string
    {
        return $this->from->isSameDay($this->from->startOfMonth()) && $this->to->isSameDay($this->from->endOfMonth()->startOfDay()) ? $this->from->format('Y-m') : null;
    }

    public function query(): array
    {
        return $this->preset === 'custom' ? ['period' => 'custom', 'from' => $this->from->toDateString(), 'to' => $this->to->toDateString()] : ['period' => $this->preset];
    }
}
