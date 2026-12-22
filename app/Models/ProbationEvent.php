<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of a contract's probation history (a meeting scheduled or moved, probation extended, confirmed, termination recorded). */
class ProbationEvent extends Model
{
    public const MEETING_SCHEDULED = 'meeting_scheduled';

    public const MEETING_RESCHEDULED = 'meeting_rescheduled';

    public const MEETING_HELD = 'meeting_held';

    public const MEETING_NOT_HELD = 'meeting_not_held';

    public const EXTENDED = 'extended';

    public const CONFIRMED = 'confirmed';

    public const TERMINATED = 'terminated';

    public $timestamps = false;

    protected $table = 'hr_probation_events';

    protected $fillable = ['contract_id', 'staff_id', 'type', 'summary', 'data', 'user_id', 'created_at'];

    protected $casts = [
        'data' => 'array',
        'created_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
