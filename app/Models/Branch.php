<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Branch extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'name',
        'code',
        'address',
        'city',
        'phone',
        'contact_person',
        'is_active',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'is_active' => 'boolean',
    ];

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function equipment()
    {
        return $this->hasMany(Equipment::class);
    }

    public function calibrationRequests()
    {
        return $this->hasMany(CalibrationRequest::class);
    }

    public function appointments()
    {
        return $this->hasMany(Appointment::class);
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }
}
