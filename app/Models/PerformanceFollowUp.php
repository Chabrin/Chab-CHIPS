<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What happened to one goal or one training need that a joint review meeting set. */
class PerformanceFollowUp extends Model
{
    public const GOAL = 'goal';

    public const TRAINING = 'training';

    public const STATUSES = [
        self::GOAL => ['met' => 'Met', 'partly' => 'Partly', 'not_met' => 'Not met'],
        self::TRAINING => ['planned' => 'Planned', 'done' => 'Done', 'cancelled' => 'Cancelled'],
    ];

    protected $table = 'performance_follow_ups';

    protected $fillable = ['review_id', 'kind', 'item_hash', 'text', 'status', 'updated_by'];
}
