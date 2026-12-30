<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EngineerAssignment extends Model
{
    use HasFactory;

    protected $fillable = [
        'calibration_request_id',
        'engineer_id',
        'assigned_by_id',
        'assigned_at',
        'is_active',
        'unassigned_at',
        'notes',
    ];

    protected $casts = [
        'calibration_request_id' => 'integer',
        'engineer_id' => 'integer',
        'assigned_by_id' => 'integer',
        'assigned_at' => 'datetime',
        'unassigned_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    public function request()
    {
        return $this->belongsTo(CalibrationRequest::class, 'calibration_request_id');
    }

    public function engineer()
    {
        return $this->belongsTo(User::class, 'engineer_id');
    }

    public function assignedBy()
    {
        return $this->belongsTo(User::class, 'assigned_by_id');
    }
}
