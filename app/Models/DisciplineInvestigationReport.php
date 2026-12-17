<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The investigator's findings: what was reviewed, what was breached, and whether there are grounds to proceed. */
class DisciplineInvestigationReport extends Model
{
    protected $table = 'discipline_investigation_reports';

    protected $fillable = ['case_id', 'records_reviewed', 'policy_breached', 'law_reference', 'summary', 'grounds', 'recorded_by'];

    protected $casts = ['grounds' => 'boolean'];

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
