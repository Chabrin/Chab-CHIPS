<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ticket extends Model
{
    public const STAGE_GROUPS = [
        'Under review' => 'In progress', 'Testing' => 'In progress', 'Awaiting deployment' => 'In progress',
        'Deferred' => 'Pending', 'Declined' => 'Pending', 'Awaiting information' => 'Pending',
    ];

    public const LEGACY_STAGES = ['open' => 'New', 'in_progress' => 'In progress', 'resolved' => 'Resolved', 'closed' => 'Closed'];

    public function getDisplayStageAttribute(): string
    {
        if ($this->status === 'in_progress' && ! $this->assigned_to && ! $this->paused_at && $this->stage !== 'Reopened') {
            return 'New';
        }

        return self::STAGE_GROUPS[$this->stage] ?? $this->stage ?? self::LEGACY_STAGES[$this->status] ?? $this->status;
    }

    protected $table = 'cb_tickets';

    protected $fillable = [
        'ticket_number',
        'user_id',
        'assigned_to',
        'subject',
        'category',
        'description',
        'priority',
        'status',
    ];

    // ── Encrypted ID accessor (used in all URLs) ──────────────────────
    public function getEncryptedIdAttribute(): string
    {
        return encrypt($this->id);
    }

    // ── Relationships ─────────────────────────────────────────────────

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(TicketReply::class)->orderBy('created_at');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(TicketAttachment::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(TicketActivity::class)->latest();
    }

    // ── Scopes ────────────────────────────────────────────────────────

    public function scopeOpen($query)
    {
        return $query->where('status', 'open');
    }

    public function scopeInProgress($query)
    {
        return $query->where('status', 'in_progress');
    }

    public function scopeResolved($query)
    {
        return $query->where('status', 'resolved');
    }

    public function scopeClosed($query)
    {
        return $query->where('status', 'closed');
    }

    // ── Helpers ───────────────────────────────────────────────────────

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }

    public function isResolved(): bool
    {
        return $this->status === 'resolved';
    }

    public function canReply(): bool
    {
        return !$this->isClosed();
    }
}