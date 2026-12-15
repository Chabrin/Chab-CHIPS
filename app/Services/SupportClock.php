<?php

namespace App\Services;

use App\Models\Ticket;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SupportClock
{
    public const DEFAULTS = ['start' => 8, 'end' => 17, 'warning' => 15, 'targets' => ['urgent' => [30, 240], 'high' => [120, 540], 'medium' => [240, 1620], 'low' => [540, 2700]]];

    public static function settings(): array
    {
        $json = DB::table('cb_support_settings')->where('id', 1)->value('settings');
        if ($json) {
            return json_decode($json, true);
        }
        $defaults = self::DEFAULTS;
        foreach (config('support.targets') as $priority => $pair) {
            foreach ($pair as $i => $value) {
                if ((int) $value > 0) {
                    $defaults['targets'][$priority][$i] = (int) $value;
                }
            }
        }

        return $defaults;
    }

    public static function add($start, int $minutes, array $calendar): Carbon
    {
        $time = Carbon::parse($start);
        while ($minutes > 0) {
            if ($time->isWeekend() || $time->hour >= $calendar['end']) {
                $time->addDay()->startOfDay();

                continue;
            }
            if ($time->hour < $calendar['start']) {
                $time->setTime($calendar['start'], 0);
            }
            $available = ($calendar['end'] - $time->hour) * 60 - $time->minute;
            $step = min($minutes, $available);
            $time->addMinutes($step);
            $minutes -= $step;
        }

        return $time;
    }

    public static function elapsed($start, $end, array $calendar): int
    {
        $day = Carbon::parse($start);
        $until = Carbon::parse($end);
        $seconds = 0;
        while ($day->lt($until)) {
            if (! $day->isWeekend()) {
                $from = max($day->timestamp, $day->copy()->setTime($calendar['start'], 0)->timestamp);
                $to = min($until->timestamp, $day->copy()->setTime($calendar['end'], 0)->timestamp);
                $seconds += max(0, $to - $from);
            }
            $day->addDay()->startOfDay();
        }

        return (int) round($seconds / 60);
    }

    public static function deadlines(Ticket $t, bool $reopen = false): void
    {
        $c = self::settings();
        $t->support_calendar = json_encode($c);
        [$response,$resolution] = $c['targets'][$t->priority];
        if (! $t->answered_at) {
            $t->response_due = self::add($t->created_at, $response, $c);
            $t->response_warning = $t->response_escalated = null;
        }
        if ($reopen) {
            $t->resolution_start = now();
            $t->paused_minutes = 0;
        }
        $t->resolution_due = $t->category === 'Feature request' ? null : self::add($t->resolution_start ?? $t->created_at, $resolution + $t->paused_minutes, $c);
        $t->resolution_warning = $t->resolution_escalated = $t->escalated_at = null;
    }

    public static function resume(Ticket $t): void
    {
        if ($t->resolution_due) {
            $c = json_decode($t->support_calendar ?? 'null', true) ?? self::settings();
            $extra = self::elapsed($t->paused_at, now(), $c);
            $t->paused_minutes += $extra;
            $t->resolution_due = self::add($t->resolution_due, $extra, $c);
        }
        $t->paused_at = null;
    }

    public static function scan(): void
    {
        if (! Schema::hasTable('cb_support_settings')) {
            return;
        }
        TicketSupport::overdue(Ticket::query(), now()->addDay())->select('id')->eachById(function ($row) {
            DB::transaction(function () use ($row) {
                $t = TicketSupport::overdue(Ticket::query(), now()->addDay())->lockForUpdate()->find($row->id);
                if (! $t) {
                    return;
                }
                $c = json_decode($t->support_calendar ?? 'null', true) ?? self::settings();
                foreach (['response', 'resolution'] as $kind) {
                    $due = $t->{$kind.'_due'};
                    if (! $due || ($kind === 'response' && $t->answered_at)) {
                        continue;
                    }
                    $late = now()->gte($due);
                    $field = $kind.($late ? '_escalated' : '_warning');
                    if ($t->$field || (! $late && (! $c['warning'] || now()->addMinutes($c['warning'])->lt($due)))) {
                        continue;
                    }
                    TicketSupport::deadlineAlert($t, $kind, $late);
                    $t->$field = now();
                    if ($late) {
                        $t->escalated_at = now();
                    }
                }
                $t->timestamps = false;
                $t->save();
            });
        });
    }
}
