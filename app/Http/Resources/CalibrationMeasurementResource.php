<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class CalibrationMeasurementResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'parameter_name' => $this->parameter_name,
            'unit' => $this->unit,
            'reference_value' => $this->reference_value,
            'measured_value' => $this->measured_value,
            'tolerance_min' => $this->tolerance_min,
            'tolerance_max' => $this->tolerance_max,
            'deviation' => $this->deviation,
            'passed' => $this->passed,
            'remarks' => $this->remarks,
            'sequence' => $this->sequence,
        ];
    }
}
