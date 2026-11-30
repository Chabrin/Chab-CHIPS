<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of an Akiba schedule as it was read, and what the check said about it (problems stop the upload from being confirmed). */
class AkibaUploadRow extends Model
{
    public $timestamps = false;

    protected $table = 'sys_hr_akiba_upload_rows';

    protected $fillable = [
        'upload_id', 'row_number', 'staff_number', 'staff_name', 'type_text', 'type', 'amount_text', 'amount', 'staff_id', 'has_consent', 'problems', 'warnings',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'has_consent' => 'boolean',
        'problems' => 'array',
        'warnings' => 'array',
    ];

    public function upload()
    {
        return $this->belongsTo(AkibaUpload::class, 'upload_id');
    }

    public function staff()
    {
        return $this->belongsTo(Staff::class, 'staff_id');
    }

    public function hasProblems(): bool
    {
        return !empty($this->problems);
    }
}
