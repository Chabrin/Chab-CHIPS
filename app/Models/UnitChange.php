<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class UnitChange extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['steps' => 'array', 'details' => 'array', 'result' => 'array', 'direct' => 'boolean', 'effective_on' => 'date'];

    public const LABELS = ['movement' => 'Tenant Movement', 'rent' => 'Rent Review',
        'status' => 'Owner & Caretaker Units', 'claim' => 'Wrong Code Claim', 'override' => 'Threshold Override'];

    public const TYPES = [1 => 'Normal rental', 2 => "Owner's Account", 3 => 'Caretaker'];

    public const PAGE = '/approvals/unit-changes';

    public static function installed(): bool
    {
        return Schema::hasTable('unit_changes');
    }

    public static function createLabel(string $kind): string
    {
        return $kind === 'status' ? 'Change Unit Use' : 'New '.self::LABELS[$kind];
    }

    public static function registerUrl(string $kind): string
    {
        return match ($kind) {
            'movement' => route('property.movements.index'),
            'rent' => route('property.escalations.index'),
            default => route('unit-changes.register', $kind),
        };
    }

    public function reference(): string
    {
        return strtoupper(substr($this->kind, 0, 3)).'-'.str_pad($this->id, 6, '0', STR_PAD_LEFT);
    }

    public function stage(): string
    {
        return match ($this->state) {
            'pending' => $this->steps[$this->step]['label'].($this->step === count($this->steps) - 1 ? ' · Final confirmation' : ' · Review'),
            'scheduled' => 'Approved · Scheduled',
            'blocked' => 'Action required',
            default => ucfirst($this->state),
        };
    }
}
