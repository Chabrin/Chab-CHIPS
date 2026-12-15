<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\Ticket;
use App\Models\User;
use App\Services\SupportClock;
use App\Services\TicketSupport;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class SupportManagementController extends Controller
{
    private function lead()
    {
        $user = auth()->user();
        abort_unless($user && ! $user->block && $user->hasRole('support_lead'), 403);
    }

    public function settings()
    {
        $this->lead();
        $team = User::with('roles')->whereHas('roles', fn ($q) => $q->whereIn('cb_roles.name', TicketSupport::TEAM))->orderBy('name')->get();

        return view('tickets.settings', ['admin' => true, 'team' => $team, 'cfg' => SupportClock::settings()]);
    }

    public function save()
    {
        $this->lead();
        $rules = ['start' => 'required|integer|between:0,22', 'end' => 'required|integer|between:1,23|gt:start', 'warning' => 'required|integer|between:0,1440'];
        foreach (SupportClock::DEFAULTS['targets'] as $key => $pair) {
            $rules["targets.$key.0"] = 'required|integer|between:1,43200';
            $rules["targets.$key.1"] = "required|integer|between:1,43200|gte:targets.$key.0";
        }
        $data = request()->validate($rules);
        array_walk_recursive($data, function (&$v) {
            $v = (int) $v;
        });
        DB::table('cb_support_settings')->upsert([['id' => 1, 'settings' => json_encode($data), 'updated_by' => auth()->id(), 'updated_at' => now(), 'created_at' => now()]], ['id'], ['settings', 'updated_by', 'updated_at']);

        return back()->with('support_success', 'Internal targets saved.');
    }

    public function create()
    {
        $this->lead();
        $data = request()->validate(['name' => 'required|string|max:100', 'email' => 'required|email|max:100', 'password' => 'required|string|min:12|max:72|confirmed']);
        $email = strtolower($data['email']);
        DB::transaction(function () use ($data, $email) {
            $role = Role::where('name', 'support_lead')->lockForUpdate()->firstOrFail();
            if (User::whereRaw('lower(email) = ?', [$email])->exists()) {
                throw ValidationException::withMessages(['email' => 'This login already exists. Use a separate support account.']);
            }
            $user = User::create(['name' => $data['name'], 'username' => 'support_'.Str::lower(Str::random(12)), 'email' => $email, 'password' => $data['password'], 'block' => false, 'sendEmail' => false, 'registerDate' => now(), 'lastvisitDate' => now(), 'activation' => '1', 'params' => [], 'resetCount' => 0, 'otpKey' => '', 'otep' => '', 'requireReset' => 1]);
            $user->roles()->attach($role->id);
        });

        return back()->with('support_success', 'Administrator created. They must change their temporary password at sign-in.');
    }

    public function toggle(int $id)
    {
        $this->lead();
        abort_if($id == auth()->id(), 403);
        $block = request()->validate(['block' => 'required|boolean'])['block'];
        DB::transaction(function () use ($id, $block) {
            $role = Role::where('name', 'support_lead')->lockForUpdate()->firstOrFail();
            $this->lead();
            $user = User::lockForUpdate()->findOrFail($id);
            abort_unless(! $user->staff_id && ! $user->staffLink()->exists() && $user->roles()->pluck('cb_roles.id')->all() === [$role->id], 403);
            if ($block && Ticket::where('assigned_to', $id)->where('status', '!=', 'closed')->exists()) {
                throw ValidationException::withMessages(['block' => 'Reassign or close outstanding tickets first.']);
            }
            $user->block = (bool) $block;
            $user->save();
        });

        return back()->with('support_success', 'Support access updated.');
    }

    public function reports()
    {
        $this->lead();
        request()->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'format' => 'nullable|in:pdf,xlsx']);
        $from = request('from') ?: now()->startOfMonth()->toDateString();
        $to = request('to') ?: now()->toDateString();
        if ($to < $from) {
            throw ValidationException::withMessages(['to' => 'Choose an end date on or after the start date.']);
        }
        $base = Ticket::whereBetween('created_at', [$from, Carbon::parse($to)->endOfDay()]);
        $rows = (clone $base)->select(['id', 'assigned_to', 'status', 'module', 'category', 'subject', 'created_at', 'answered_at', 'resolved_at'])->with('assignedTo:id,name')->withCount(['activities as reopens' => fn ($q) => $q->where('description', 'Reopened')])->get();
        $done = $rows->whereIn('status', ['closed', 'resolved']);
        $active = $rows->whereIn('status', ['open', 'in_progress']);
        $avg = function ($set, $field) {
            $v = $set->whereNotNull($field)->avg(fn ($t) => max(0, strtotime($t->$field) - $t->created_at->timestamp) / 3600);

            return $v === null ? 'N/A' : round($v, 2).' h';
        };
        $summary = ['Received' => $rows->count(), 'Resolved incl. closed' => $done->count(), 'Outstanding' => $active->count(), 'Overdue' => TicketSupport::overdue(clone $base)->count(), 'Reopened tickets' => $rows->where('reopens', '>', 0)->count(), 'Resolution rate' => $rows->count() ? round(100 * $done->count() / $rows->count(), 1).'%' : 'N/A', 'Avg. first response' => $avg($rows, 'answered_at'), 'Avg. resolution' => $avg($done, 'resolved_at')];
        $tables = [];
        foreach (['By module' => fn ($t) => $t->module ?: 'Unspecified', 'Request types' => fn ($t) => $t->category ?: 'Unspecified', 'Monthly trends' => fn ($t) => $t->created_at->format('Y-m'), 'By current owner' => fn ($t) => $t->assignedTo?->name.' #'.($t->assigned_to ?? 'Unassigned')] as $title => $key) {
            $tables[$title] = [['Group', 'Received', 'Resolved', 'Avg. response', 'Avg. resolution']];
            foreach ($rows->groupBy($key)->sortKeys() as $label => $group) {
                $closed = $group->whereIn('status', ['closed', 'resolved']);
                $tables[$title][] = [$label, $group->count(), $closed->count(), $avg($group, 'answered_at'), $avg($closed, 'resolved_at')];
            }
        }
        $ages = ['0-6 days' => 0, '7-13 days' => 0, '14-29 days' => 0, '30+ days' => 0];
        foreach ($active as $t) {
            $days = $t->created_at->diffInDays(now());
            $ages[match (true) {
                $days < 7 => '0-6 days',$days < 14 => '7-13 days',$days < 30 => '14-29 days',default => '30+ days'
            }]++;
        }
        $tables['Outstanding by age'] = [array_keys($ages), array_values($ages)];
        $tables['Repeated subjects'] = [['Module and subject', 'Tickets']];
        foreach ($rows->countBy(fn ($t) => Str::lower(trim($t->module.' / '.$t->subject)))->sortDesc() as $key => $count) {
            if ($count > 1) {
                $tables['Repeated subjects'][] = [$key, $count];
            }
        }
        $admin = true;
        $report = compact('from', 'to', 'summary', 'tables', 'admin');
        if (request('format') === 'pdf') {
            return Pdf::loadView('tickets.report-pdf', $report)->download('support.pdf');
        }
        if (request('format') === 'xlsx') {
            return response()->streamDownload(function () use ($tables, $summary, $from, $to) {
                $book = new Spreadsheet;
                $sheet = $book->getActiveSheet();
                $sheet->getDefaultColumnDimension()->setWidth(24);
                $sheet->getColumnDimension('A')->setWidth(48);
                $i = 1;
                foreach (['Support '.$from.' to '.$to => array_map(null, array_keys($summary), array_values($summary))] + $tables as $title => $lines) {
                    $sheet->setCellValue('A'.$i, $title)->getStyle('A'.$i)->getFont()->setBold(true);
                    $i++;
                    foreach ($lines as $line) {
                        foreach ($line as $j => $value) {
                            $sheet->setCellValueExplicit([$j + 1, $i], $value, is_int($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                        }
                        $i++;
                    }
                    $i++;
                }
                (new Xlsx($book))->save('php://output');
            }, 'support.xlsx');
        }

        return view('tickets.reports', $report);
    }
}
