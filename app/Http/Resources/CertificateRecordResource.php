<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\FormatsSummaries;
use Illuminate\Http\Resources\Json\JsonResource;

class CertificateRecordResource extends JsonResource
{
    use FormatsSummaries;

    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'certificate_number' => $this->certificate_number,
            'verification_code' => $this->verification_code,
            'status' => $this->status,
            'issued_at' => $this->issued_at ? $this->issued_at->toJSON() : null,
            'calibration_report_id' => $this->calibration_report_id,
            'calibration_request_id' => $this->calibration_request_id,
            'request' => $this->request ? [
                'id' => $this->request->id,
                'request_number' => $this->request->request_number,
                'status' => $this->request->status,
            ] : null,
            'equipment' => $this->equipmentSummary($this->equipment),
            'organization' => $this->organization ? [
                'id' => $this->organization->id,
                'name' => $this->organization->name,
            ] : null,
            'issued_by' => $this->userSummary($this->issuedBy),
            'revoked_at' => $this->revoked_at ? $this->revoked_at->toJSON() : null,
            'revocation_reason' => $this->revocation_reason,
            'download_url' => url('/api/v1/certificates/'.$this->id.'/download'),
            'created_at' => $this->created_at ? $this->created_at->toJSON() : null,
            'updated_at' => $this->updated_at ? $this->updated_at->toJSON() : null,
        ];
    }
}
