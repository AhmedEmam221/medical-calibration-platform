<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CalibrationReport extends Model
{
    use HasFactory;

    protected $fillable = [
        'calibration_request_id',
        'equipment_id',
        'engineer_id',
        'status',
        'current_version_id',
        'overall_result',
        'calibration_date',
        'next_due_date',
        'submitted_at',
        'last_submitted_at',
        'submission_count',
        'last_submission_key',
        'technically_approved_at',
        'technically_approved_by_id',
        'final_approved_at',
        'final_approved_by_id',
    ];

    protected $casts = [
        'calibration_request_id' => 'integer',
        'equipment_id' => 'integer',
        'engineer_id' => 'integer',
        'current_version_id' => 'integer',
        'technically_approved_by_id' => 'integer',
        'final_approved_by_id' => 'integer',
        'calibration_date' => 'date',
        'next_due_date' => 'date',
        'submitted_at' => 'datetime',
        'last_submitted_at' => 'datetime',
        'submission_count' => 'integer',
        'technically_approved_at' => 'datetime',
        'final_approved_at' => 'datetime',
    ];

    public function request()
    {
        return $this->belongsTo(CalibrationRequest::class, 'calibration_request_id');
    }

    public function equipment()
    {
        return $this->belongsTo(Equipment::class);
    }

    public function engineer()
    {
        return $this->belongsTo(User::class, 'engineer_id');
    }

    public function currentVersion()
    {
        return $this->belongsTo(CalibrationReportVersion::class, 'current_version_id');
    }

    public function versions()
    {
        return $this->hasMany(CalibrationReportVersion::class)->orderBy('version_number');
    }

    public function reviews()
    {
        return $this->hasMany(ReportReview::class)->orderBy('id');
    }

    public function certificate()
    {
        return $this->hasOne(CertificateRecord::class, 'calibration_report_id');
    }

    public function technicallyApprovedBy()
    {
        return $this->belongsTo(User::class, 'technically_approved_by_id');
    }

    public function finalApprovedBy()
    {
        return $this->belongsTo(User::class, 'final_approved_by_id');
    }

    public function isEditable(): bool
    {
        return in_array($this->status, \App\Support\ReportStatus::EDITABLE, true);
    }
}
