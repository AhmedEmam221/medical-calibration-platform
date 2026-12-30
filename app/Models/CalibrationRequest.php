<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CalibrationRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'request_number',
        'organization_id',
        'branch_id',
        'requested_by_id',
        'description',
        'priority',
        'status',
        'scheduled_date',
        'acknowledged_at',
        'acknowledged_by_id',
        'work_started_at',
        'cancellation_reason',
        'cancelled_at',
        'cancelled_by_id',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'branch_id' => 'integer',
        'requested_by_id' => 'integer',
        'acknowledged_by_id' => 'integer',
        'cancelled_by_id' => 'integer',
        'scheduled_date' => 'date',
        'acknowledged_at' => 'datetime',
        'work_started_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function requestedBy()
    {
        return $this->belongsTo(User::class, 'requested_by_id');
    }

    public function acknowledgedBy()
    {
        return $this->belongsTo(User::class, 'acknowledged_by_id');
    }

    public function cancelledBy()
    {
        return $this->belongsTo(User::class, 'cancelled_by_id');
    }

    public function items()
    {
        return $this->hasMany(CalibrationRequestItem::class);
    }

    public function equipment()
    {
        return $this->belongsToMany(Equipment::class, 'calibration_request_items')
            ->withPivot('notes')
            ->withTimestamps();
    }

    public function appointments()
    {
        return $this->hasMany(Appointment::class);
    }

    /** Most recent appointment, regardless of status. */
    public function appointment()
    {
        return $this->hasOne(Appointment::class)->latestOfMany();
    }

    public function assignments()
    {
        return $this->hasMany(EngineerAssignment::class);
    }

    /** Current active engineer assignment, if any. */
    public function activeAssignment()
    {
        return $this->hasOne(EngineerAssignment::class)->ofMany(
            ['id' => 'max'],
            function ($query) {
                $query->where('is_active', true);
            }
        );
    }

    public function reports()
    {
        return $this->hasMany(CalibrationReport::class);
    }

    public function certificates()
    {
        return $this->hasMany(CertificateRecord::class);
    }
}
