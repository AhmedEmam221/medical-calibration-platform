<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Models\EquipmentDocument;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class EquipmentDocumentController extends ApiController
{
    public function __construct(private AuditService $audit)
    {
    }

    /** GET /equipment-documents/{equipment_document}/download */
    public function download(EquipmentDocument $equipmentDocument): BinaryFileResponse
    {
        $this->authorize('view', $equipmentDocument);

        $disk = Storage::disk('equipment_documents');

        if (! $disk->exists($equipmentDocument->file_path)) {
            throw ApiException::notFound('The document file is no longer available on the server.');
        }

        return response()->download(
            $disk->path($equipmentDocument->file_path),
            $equipmentDocument->original_name,
            ['Content-Type' => $equipmentDocument->mime_type ?: 'application/octet-stream']
        );
    }

    /** DELETE /equipment-documents/{equipment_document} */
    public function destroy(EquipmentDocument $equipmentDocument): JsonResponse
    {
        $this->authorize('delete', $equipmentDocument);

        $this->audit->log('equipment_document.deleted', $equipmentDocument, [
            'equipment_id' => $equipmentDocument->equipment_id,
            'title' => $equipmentDocument->title,
            'original_name' => $equipmentDocument->original_name,
        ], [], "Document {$equipmentDocument->title} deleted.");

        Storage::disk('equipment_documents')->delete($equipmentDocument->file_path);
        $equipmentDocument->delete();

        return $this->respond(null, 'Document deleted.');
    }
}
