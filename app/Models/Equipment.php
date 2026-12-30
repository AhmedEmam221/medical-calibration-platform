<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Equipment extends Model
{
    use HasFactory;

    /** Explicit table name: "equipment" is both singular and plural in this domain. */
    protected $table = 'equipment';

    protected $fillable = [
        'organization_id',
        'branch_id',
        'category_id',
        'name',
        'manufacturer',
        'model',
        'serial_number',
        'asset_tag',
        'calibration_interval_months',
        'last_calibration_date',
        'next_calibration_due_date',
        'equipment_operational_status',
        'notes',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'branch_id' => 'integer',
        'category_id' => 'integer',
        'calibration_interval_months' => 'integer',
        'last_calibration_date' => 'date',
        'next_calibration_due_date' => 'date',
    ];

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function category()
    {
        return $this->belongsTo(EquipmentCategory::class, 'category_id');
    }

    public function documents()
    {
        return $this->hasMany(EquipmentDocument::class);
    }

    public function requestItems()
    {
        return $this->hasMany(CalibrationRequestItem::class);
    }

    public function calibrationRequests()
    {
        return $this->belongsToMany(CalibrationRequest::class, 'calibration_request_items')
            ->withPivot('notes')
            ->withTimestamps();
    }

    public function reports()
    {
        return $this->hasMany(CalibrationReport::class);
    }

    public function certificates()
    {
        return $this->hasMany(CertificateRecord::class);
    }

    public function isRetired(): bool
    {
        return $this->equipment_operational_status === \App\Support\EquipmentStatus::RETIRED;
    }
}
