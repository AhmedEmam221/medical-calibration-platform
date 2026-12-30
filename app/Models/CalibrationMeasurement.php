<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CalibrationMeasurement extends Model
{
    use HasFactory;

    protected $fillable = [
        'calibration_report_version_id',
        'parameter_name',
        'unit',
        'reference_value',
        'measured_value',
        'tolerance_min',
        'tolerance_max',
        'deviation',
        'passed',
        'remarks',
        'sequence',
    ];

    protected $casts = [
        'reference_value' => 'float',
        'measured_value' => 'float',
        'tolerance_min' => 'float',
        'tolerance_max' => 'float',
        'deviation' => 'float',
        'passed' => 'boolean',
        'sequence' => 'integer',
    ];

    public function version()
    {
        return $this->belongsTo(CalibrationReportVersion::class, 'calibration_report_version_id');
    }
}
