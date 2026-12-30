<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CalibrationRequestItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'calibration_request_id',
        'equipment_id',
        'notes',
    ];

    protected $casts = [
        'calibration_request_id' => 'integer',
        'equipment_id' => 'integer',
    ];

    public function request()
    {
        return $this->belongsTo(CalibrationRequest::class, 'calibration_request_id');
    }

    public function equipment()
    {
        return $this->belongsTo(Equipment::class);
    }
}
