<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Organization extends Model
{
    use HasFactory;

    public const TYPE_CALIBRATION_COMPANY = 'calibration_company';
    public const TYPE_CUSTOMER = 'customer';
    public const TYPES = [self::TYPE_CALIBRATION_COMPANY, self::TYPE_CUSTOMER];

    protected $fillable = [
        'name',
        'type',
        'code',
        'email',
        'phone',
        'address',
        'city',
        'country',
        'contact_person',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function branches()
    {
        return $this->hasMany(Branch::class);
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function members()
    {
        return $this->belongsToMany(User::class, 'organization_user')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function equipment()
    {
        return $this->hasMany(Equipment::class);
    }

    public function calibrationRequests()
    {
        return $this->hasMany(CalibrationRequest::class);
    }

    public function certificates()
    {
        return $this->hasMany(CertificateRecord::class);
    }
}
