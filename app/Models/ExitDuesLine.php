<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of final dues: an amount owed to the person (earning) or by them (deduction). */
class ExitDuesLine extends Model
{
    public const EARNING = 'earning';
    public const DEDUCTION = 'deduction';

    protected $table = 'hr_exit_dues_lines';

    protected $fillable = ['dues_id', 'line_key', 'direction', 'label', 'system_amount', 'amount', 'basis', 'reason', 'note', 'sort'];

    protected $casts = [
        'system_amount' => 'decimal:2',
        'amount' => 'decimal:2',
    ];

    public function dues()
    {
        return $this->belongsTo(ExitDues::class, 'dues_id');
    }

    /** A line only HR can fill in: the system has no figure for it. */
    public function isManual(): bool
    {
        return $this->system_amount === null;
    }

    /** HR changed what the system worked out. */
    public function isChanged(): bool
    {
        return !$this->isManual() && round((float) $this->amount, 2) !== round((float) $this->system_amount, 2);
    }
}
