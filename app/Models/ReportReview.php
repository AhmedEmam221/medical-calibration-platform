<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ReportReview extends Model
{
    use HasFactory;

    protected $fillable = [
        'calibration_report_id',
        'calibration_report_version_id',
        'reviewer_id',
        'stage',
        'decision',
        'comments',
        'started_at',
        'decided_at',
    ];

    protected $casts = [
        'calibration_report_id' => 'integer',
        'calibration_report_version_id' => 'integer',
        'reviewer_id' => 'integer',
        'started_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    public function report()
    {
        return $this->belongsTo(CalibrationReport::class, 'calibration_report_id');
    }

    public function version()
    {
        return $this->belongsTo(CalibrationReportVersion::class, 'calibration_report_version_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
