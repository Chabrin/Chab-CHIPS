<?php

namespace App\Models;

use App\Observers\AuditLogsObserver;
use Illuminate\Database\Eloquent\Model;

class Department extends Model
{
    protected static function boot()
    {
        parent::boot();
        static::observe(AuditLogsObserver::class);
    }
    protected $table = 'sys_set_departments';
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = [
        'date_time',
        'department_name',
        'head_staff_id',
        'alternate_staff_id',
    ];
    public function positions()
{
    return $this->hasMany(Position::class, 'department_id');
}

    /** The selected head of department (see DepartmentHeads for whether they can still act as one). */
    public function head()
    {
        return $this->belongsTo(Staff::class, 'head_staff_id');
    }

    public function alternate()
    {
        return $this->belongsTo(Staff::class, 'alternate_staff_id');
    }
}
