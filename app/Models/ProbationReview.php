<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What has happened to one contract's probation (UAT A4): the review meeting and the outcome. A contract with no row is in progress
 * with no meeting yet. See ProbationReviews for the rules.
 */
class ProbationReview extends Model
{
    public const CONFIRMED = 'confirmed';

    public const TERMINATED = 'terminated';

    protected $table = 'hr_probation_reviews';

    protected $fillable = [
        'contract_id', 'staff_id', 'meeting_at', 'meeting_venue', 'meeting_attendees', 'meeting_scheduled_by', 'meeting_scheduled_at',
        'outcome', 'outcome_at', 'outcome_by', 'outcome_comments', 'evaluation_document_id',
        'termination_reasons', 'termination_notice_date', 'termination_response', 'termination_letter_document_id', 'last_reminder_on',
    ];

    protected $casts = [
        'meeting_at' => 'datetime',
        'meeting_scheduled_at' => 'datetime',
        'meeting_attendees' => 'array',
        'outcome_at' => 'datetime',
        'termination_notice_date' => 'date',
        'last_reminder_on' => 'date',
    ];

    public function contract()
    {
        return $this->belongsTo(Contract::class, 'contract_id');
    }

    public function staff()
    {
        return $this->belongsTo(Staff::class, 'staff_id');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'outcome_by');
    }

    public function hasOutcome(): bool
    {
        return !empty($this->outcome);
    }
}
