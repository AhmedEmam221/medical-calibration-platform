<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CalibrationReportVersion extends Model
{
    use HasFactory;

    protected $fillable = [
        'calibration_report_id',
        'version_number',
        'created_by_id',
        'is_submitted',
        'submitted_at',
        'calibration_date',
        'next_due_date',
        'overall_result',
        'summary',
        'environmental_conditions',
        'standards_used',
    ];

    protected $casts = [
        'calibration_report_id' => 'integer',
        'created_by_id' => 'integer',
        'version_number' => 'integer',
        'is_submitted' => 'boolean',
        'submitted_at' => 'datetime',
        'calibration_date' => 'date',
        'next_due_date' => 'date',
        'environmental_conditions' => 'array',
        'standards_used' => 'array',
    ];

    public function report()
    {
        return $this->belongsTo(CalibrationReport::class, 'calibration_report_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function measurements()
    {
        return $this->hasMany(CalibrationMeasurement::class, 'calibration_report_version_id')
            ->orderBy('sequence')
            ->orderBy('id');
    }

    public function reviews()
    {
        return $this->hasMany(ReportReview::class, 'calibration_report_version_id');
    }
}
