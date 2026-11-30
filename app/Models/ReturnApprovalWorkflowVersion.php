<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReturnApprovalWorkflowVersion extends Model
{
    public $timestamps = false;
    protected $guarded = [];
    protected $casts = ['steps' => 'array', 'created_at' => 'datetime'];

    public function author()
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function levels(): array
    {
        $levels = [];
        foreach ($this->steps as $index => $step) $levels[$index + 1] = $step['seats'];
        return $levels;
    }
}
