<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

class TicketSupport
{
    const TEAM = ['support_developer', 'support_lead'];

    const CLIENT = ['directors', 'it_department'];

    public static function team($roles = self::TEAM)
    {
        return User::where('block', false)->whereHas('roles', fn ($q) => $q->whereIn('cb_roles.name', $roles));
    }

    public static function alert(Ticket $ticket, string $event, bool $client = false, bool $broadcast = false)
    {
        $users = $client ? [$ticket->user] : self::team($broadcast ? self::TEAM : ($event === 'Overdue' ? ['support_lead'] : self::TEAM))
            ->when(! $broadcast && $ticket->assigned_to && $event !== 'Overdue', fn ($q) => $q->whereKey($ticket->assigned_to))->get();
        foreach ($users as $user) {
            if (! $user) {
                continue;
            }
            $url = route($client ? 'tickets.show' : 'tickets.admin.show', $ticket->encrypted_id, false);
            $title = $ticket->ticket_number.' · '.$event;
            $message = ucfirst($ticket->priority).' priority. Open the support ticket for details.';
            Notification::create(['type' => 'SupportTicket', 'notifiable_type' => User::class, 'notifiable_id' => $user->id, 'title' => $title, 'message' => $message, 'action_url' => $url, 'data' => ['ticket_id' => $ticket->id]]);
            if (config('support.email') && $user->email && ($broadcast || $ticket->priority === 'urgent' || $event === 'Overdue')) {
                app()->terminating(fn () => rescue(fn () => Mail::raw($message."\n".url($url), fn ($mail) => $mail->to($user->email)->subject($title))));
            }
        }
    }

    public static function deadlineAlert(Ticket $ticket, string $kind, bool $late): void
    {
        $users = self::team()->where(function ($q) use ($ticket, $late) {
            if ($ticket->assigned_to) {
                $q->whereKey($ticket->assigned_to);
            }
            if ($late || ! $ticket->assigned_to) {
                $q->orWhereHas('roles', fn ($r) => $r->where('cb_roles.name', 'support_lead'));
            }
        })->get();
        foreach ($users as $user) {
            Notification::create(['type' => 'SupportTicket', 'notifiable_type' => User::class, 'notifiable_id' => $user->id,
                'title' => $ticket->ticket_number.' - '.ucfirst($kind).($late ? ' overdue' : ' due soon'),
                'message' => 'Internal target: '.$ticket->{$kind.'_due'}.' EAT',
                'action_url' => route('tickets.admin.show', $ticket->encrypted_id, false), 'data' => ['ticket_id' => $ticket->id]]);
        }
    }

    public static function overdue($query, $until = null)
    {
        $until ??= now();

        return $query->whereIn('status', ['open', 'in_progress'])->whereNull('paused_at')->where(fn ($q) => $q->where('resolution_due', '<=', $until)->orWhere(fn ($s) => $s->whereNull('answered_at')->where('response_due', '<=', $until)));
    }
}
