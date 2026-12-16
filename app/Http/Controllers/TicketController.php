<?php

namespace App\Http\Controllers;

use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketReply;
use App\Services\SupportClock;
use App\Services\TicketSupport as Support;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class TicketController extends Controller
{
    const TYPES = ['System bug', 'Data discrepancy', 'Access and permissions', 'Performance', 'Feature request', 'Enhancement', 'Configuration', 'Report request', 'User assistance', 'Outage'];

    const STAGES = ['Under review', 'In progress', 'Awaiting information', 'Testing', 'Awaiting deployment', 'Resolved', 'Deferred', 'Declined'];

    const FILES = ['attachments' => 'nullable|array|max:5', 'attachments.*' => 'file|max:5120|mimes:jpg,jpeg,png,webp,pdf,docx,xlsx,txt,csv'];

    private function access(bool $admin)
    {
        abort_unless(! auth()->user()?->block && auth()->user()?->hasRole($admin ? Support::TEAM : Support::CLIENT), 403);
    }

    private function ticket($id, $admin = false, $lock = false)
    {
        $this->access($admin);
        try {
            $key = decrypt($id);
        } catch (DecryptException) {
            abort(404);
        }
        $t = Ticket::when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($key);
        abort_unless($admin || $t->user_id == auth()->id() || auth()->user()->hasRole('directors'), 403);

        return $t;
    }

    private function listing($admin, $export = false)
    {
        $this->access($admin);
        $all = $admin || (auth()->user()->hasRole('directors') && request('queue') === 'all');
        $base = Ticket::with('user', 'assignedTo')->when(! $all, fn ($q) => $q->where('user_id', auth()->id()));
        $stats = (clone $base)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        if ($admin) {
            match (request('queue')) {
                'mine' => $base->where('assigned_to', auth()->id()),
                'unassigned' => $base->whereNull('assigned_to')->whereIn('status', ['open', 'in_progress']),
                'overdue' => Support::overdue($base),
                default => null
            };
        }
        foreach (['priority', 'status', 'module', 'category', 'stage', 'assigned_to'] as $key) {
            if (request()->filled($key)) {
                $value = request()->string($key)->toString();
                if ($key === 'stage') {
                    $legacy = array_search($value, Ticket::LEGACY_STAGES, true);
                    $base->where(function ($query) use ($value, $legacy) {
                        $query->where('stage', $value);
                        if ($legacy !== false) {
                            $query->orWhere(fn ($old) => $old->whereNull('stage')->where('status', $legacy));
                        }
                    });
                } else {
                    $base->where($key, $value);
                }
            }
        }
        if ($term = request()->string('search')->trim()->toString()) {
            $base->where(fn ($q) => $q->where('subject', 'ilike', "%$term%")->orWhere('ticket_number', 'ilike', "%$term%"));
        }
        $base->latest('updated_at');
        if ($export) {
            return response()->streamDownload(function () use ($base) {
                $f = fopen('php://output', 'w');
                fputcsv($f, ['Ticket', 'Subject', 'Module', 'Category', 'Priority', 'Stage', 'Developer', 'Created', 'First response', 'Resolved', 'Due']);
                foreach ($base->lazy() as $t) {
                    fputcsv($f, array_map(fn ($v) => preg_match('/^\s*[=+@-]/', (string) $v) ? "'".$v : $v, [$t->ticket_number, $t->subject, $t->module, $t->category, $t->priority, $t->stage ?? $t->status, $t->assignedTo?->name, $t->created_at, $t->answered_at, $t->resolved_at, $t->resolution_due]));
                }
                fclose($f);
            }, 'support.csv');
        }
        $tickets = $base->paginate(20)->withQueryString();
        $team = $admin ? Support::team()->orderBy('name')->get() : [];

        return view('tickets.queue', compact('tickets', 'stats', 'admin', 'team'));
    }

    public function myTickets()
    {
        return $this->listing(false);
    }

    public function adminIndex()
    {
        return $this->listing(true);
    }

    public function adminExport()
    {
        return $this->listing(true, true);
    }

    public function create()
    {
        $this->access(false);

        return view('tickets.create', ['categories' => self::TYPES]);
    }

    private function files($t, $reply = null)
    {
        foreach (request()->file('attachments', []) as $file) {
            $path = $file->store('tickets/'.$t->id, 'local');
            throw_unless($path, \RuntimeException::class, 'File storage failed');
            $t->attachments()->create(['reply_id' => $reply?->id, 'path' => $path, 'original_name' => Str::limit($file->getClientOriginalName(), 240), 'mime_type' => $file->getMimeType(), 'size' => $file->getSize()]);
        }
    }

    private function log($t, $event)
    {
        $t->activities()->create(['user_id' => auth()->id(), 'description' => $event]);
    }

    public function store()
    {
        $this->access(false);
        $data = request()->validate(self::FILES + ['subject' => 'required|string|max:150', 'module' => 'required|string|max:150', 'category' => 'required|in:'.implode(',', self::TYPES), 'priority' => 'required|in:low,medium,high,urgent', 'description' => 'required|string|max:3000']);

        return DB::transaction(function () use ($data) {
            unset($data['attachments']);
            $t = new Ticket;
            $t->forceFill($data + ['ticket_number' => 'TKT-'.date('Y').'-'.strtoupper(bin2hex(random_bytes(5))), 'user_id' => auth()->id(), 'status' => 'open', 'stage' => 'New', 'created_at' => now()]);
            SupportClock::deadlines($t);
            $t->save();
            $this->files($t);
            $this->log($t, 'Submitted');
            Support::alert($t, 'New request', false, true);

            return redirect()->route('tickets.show', $t->encrypted_id);
        });
    }

    private function detail($id, $admin)
    {
        $t = $this->ticket($id, $admin);
        $t->load(['user', 'assignedTo', 'attachments' => fn ($q) => $q->whereNull('reply_id'), 'replies' => fn ($q) => $q->when(! $admin, fn ($r) => $r->where('is_internal_note', false))->with('sender', 'attachments')]);
        $team = $admin ? Support::team()->orderBy('name')->get() : [];

        return view('tickets.detail', compact('admin', 't', 'team'));
    }

    public function show($encryptedId)
    {
        return $this->detail($encryptedId, false);
    }

    public function adminShow($encryptedId)
    {
        return $this->detail($encryptedId, true);
    }

    public function markRead($encryptedId)
    {
        $t = $this->ticket($encryptedId);
        abort_unless($t->user_id == auth()->id(), 403);
        $t->replies()->where('is_internal_note', false)->update(['read_by_user' => true]);

        return response()->json(['ok' => true]);
    }

    public function adminAssign($encryptedId)
    {
        return DB::transaction(function () use ($encryptedId) {
            $t = $this->ticket($encryptedId, true, true);
            abort_if(in_array($t->status, ['closed', 'resolved']), 409);
            $data = request()->validate(['assigned_to' => 'required|integer', 'priority' => 'required|in:low,medium,high,urgent']);
            abort_unless(auth()->user()->hasRole('support_lead') || (! $t->assigned_to && $data['assigned_to'] == auth()->id() && $data['priority'] === $t->priority), 403);
            $user = Support::team()->lockForUpdate()->findOrFail($data['assigned_to']);
            if ($t->priority !== $data['priority']) {
                $t->priority = $data['priority'];
                SupportClock::deadlines($t);
                $t->escalated_at = null;
            }
            $t->assigned_to = $user->id;
            if ($t->status === 'open') {
                $t->status = 'in_progress';
                $t->stage = 'Under review';
            }
            $t->save();
            $this->log($t, "Assigned to #$user->id · $t->priority");
            Support::alert($t, 'Assigned');
            Support::alert($t, 'Developer assigned', true);

            return back();
        });
    }

    public function reply($encryptedId)
    {
        return $this->updateThread($encryptedId, false);
    }

    public function adminReply($encryptedId)
    {
        return $this->updateThread($encryptedId, true);
    }

    public function adminUpdateStatus($encryptedId)
    {
        return $this->updateThread($encryptedId, true);
    }

    private function updateThread($id, $admin)
    {
        return DB::transaction(function () use ($id, $admin) {
            $t = $this->ticket($id, $admin, true);
            abort_if($t->isClosed(), 409);
            abort_unless($admin ? ($t->assigned_to == auth()->id() || auth()->user()->hasRole('support_lead')) : $t->user_id == auth()->id(), 403);
            $note = $admin && request()->boolean('internal');
            $confirm = ! $admin && request()->boolean('confirm');
            request()->validate(self::FILES + ['body' => $confirm ? 'nullable|string|max:5000' : 'required|string|max:5000', 'technical' => 'nullable|string|max:10000', 'stage' => 'nullable|in:'.implode(',', self::STAGES)]);
            $stage = null;
            if ($admin) {
                if (request()->filled('technical')) {
                    $t->technical = request('technical');
                }
                if (! $note) {
                    $t->answered_at ??= now();
                    $stage = request('stage');
                    abort_if($stage && $t->isResolved(), 409);
                    if ($stage === 'Resolved') {
                        abort_unless($t->stage === 'Awaiting deployment', 422);
                        request()->validate(['deployed' => 'accepted'], ['deployed.accepted' => 'Confirm deployment before resolving this ticket.']);
                        $t->resolved_at = now();
                    }
                }
            } elseif ($confirm) {
                abort_unless($t->isResolved(), 409);
                request()->validate(['attachments' => 'prohibited', 'body' => 'prohibited']);
                $stage = 'Closed';
            } elseif ($t->isResolved() || in_array($t->stage, ['Awaiting information', 'Declined'])) {
                $stage = $t->isResolved() ? 'Reopened' : 'In progress';
                $t->resolved_at = null;
                $t->escalated_at = null;
            }
            if ($stage) {
                if (in_array($stage, ['Awaiting information', 'Deferred', 'Declined'])) {
                    $t->paused_at ??= now();
                } elseif ($t->paused_at) {
                    SupportClock::resume($t);
                }
                if ($stage === 'Reopened') {
                    SupportClock::deadlines($t, true);
                }
                $t->stage = $stage;
                $t->status = match ($stage) {
                    'Resolved' => 'resolved','Closed' => 'closed',default => 'in_progress'
                };
            }
            $t->updated_at = now();
            $t->save();
            $reply = $t->replies()->create(['sender_id' => auth()->id(), 'sender_role' => $admin ? 'admin' : 'user', 'is_internal_note' => $note, 'body' => $confirm ? 'Resolution confirmed' : request('body'), 'read_by_user' => ! $admin, 'read_by_admin' => $admin]);
            $this->files($t, $reply);
            $event = $note ? 'Internal note' : ($stage ?? 'New reply');
            $this->log($t, $event);
            if (! $note) {
                Support::alert($t, $event, $admin);
            }

            return back();
        });
    }

    public function downloadAttachment($encryptedId)
    {
        try {
            $key = decrypt($encryptedId);
        } catch (DecryptException) {
            abort(404);
        }
        $a = TicketAttachment::findOrFail($key);
        $admin = auth()->user()->hasRole(Support::TEAM);
        $this->ticket(encrypt($a->ticket_id), $admin);
        if (! $admin && $a->reply_id) {
            abort_unless(TicketReply::whereKey($a->reply_id)->where('is_internal_note', false)->exists(), 403);
        }

        abort_unless(Storage::disk('local')->exists($a->path), 404);

        return Storage::disk('local')->download($a->path, $a->original_name, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
