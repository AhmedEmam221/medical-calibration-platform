<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Appointment extends Model
{
    use HasFactory;

    public const STATUS_SCHEDULED = 'SCHEDULED';
    public const STATUS_COMPLETED = 'COMPLETED';
    public const STATUS_CANCELLED = 'CANCELLED';
    public const STATUSES = [self::STATUS_SCHEDULED, self::STATUS_COMPLETED, self::STATUS_CANCELLED];

    protected $fillable = [
        'calibration_request_id',
        'branch_id',
        'scheduled_date',
        'start_time',
        'end_time',
        'location',
        'status',
        'notes',
        'created_by_id',
    ];

    protected $casts = [
        'calibration_request_id' => 'integer',
        'branch_id' => 'integer',
        'created_by_id' => 'integer',
        'scheduled_date' => 'date',
    ];

    public function request()
    {
        return $this->belongsTo(CalibrationRequest::class, 'calibration_request_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }
}
