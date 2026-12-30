<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CertificateRecord extends Model
{
    use HasFactory;

    public const STATUS_ISSUED = 'ISSUED';
    public const STATUS_REVOKED = 'REVOKED';
    public const STATUSES = [self::STATUS_ISSUED, self::STATUS_REVOKED];

    protected $fillable = [
        'certificate_number',
        'calibration_report_id',
        'calibration_request_id',
        'equipment_id',
        'organization_id',
        'issued_by_id',
        'issued_at',
        'status',
        'verification_code',
        'file_path',
        'revoked_at',
        'revocation_reason',
    ];

    protected $casts = [
        'calibration_report_id' => 'integer',
        'calibration_request_id' => 'integer',
        'equipment_id' => 'integer',
        'organization_id' => 'integer',
        'issued_by_id' => 'integer',
        'issued_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function report()
    {
        return $this->belongsTo(CalibrationReport::class, 'calibration_report_id');
    }

    public function request()
    {
        return $this->belongsTo(CalibrationRequest::class, 'calibration_request_id');
    }

    public function equipment()
    {
        return $this->belongsTo(Equipment::class);
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function issuedBy()
    {
        return $this->belongsTo(User::class, 'issued_by_id');
    }
}
