<?php

namespace App\Models;

use App\Observers\AuditLogsObserver;
use Illuminate\Database\Eloquent\Model;

/**
 * One way a staff member can leave (see the hr_exit_ways migration). The eleven built-in ways keep the numbers the termination records
 * hold; HR's own start at 12. Read through App\Services\Exits\ExitTypes everywhere an exit is shown or checked.
 */
class ExitWay extends Model
{
    protected static function boot()
    {
        parent::boot();
        static::observe(AuditLogsObserver::class);
    }

    protected $table = 'hr_exit_ways';

    protected $fillable = ['key', 'name', 'hint', 'expects_notice', 'requires_documents', 'sends_clearance_notice', 'is_active', 'is_builtin', 'is_core', 'sort_order'];

    protected $casts = [
        'expects_notice' => 'boolean',
        'requires_documents' => 'boolean',
        'sends_clearance_notice' => 'boolean',
        'is_active' => 'boolean',
        'is_builtin' => 'boolean',
        'is_core' => 'boolean',
        'sort_order' => 'integer',
    ];
}
