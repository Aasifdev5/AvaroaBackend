<?php

namespace App\Http\Controllers\Api\Driver;

use App\Http\Controllers\Controller;
use App\Models\DriverDocument;
use App\Services\FileUploadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class DocumentController extends Controller
{
    protected FileUploadService $fileUploadService;

    public function __construct(FileUploadService $fileUploadService)
    {
        $this->fileUploadService = $fileUploadService;
    }

    /**
     * List all documents
     */
    public function index(Request $request)
    {
        $driver = $request->user()->driver;

        if (!$driver) {
            return response()->json(['error' => 'Driver profile not found'], 404);
        }

        $documents = $driver->documents()->get()->map(function ($doc) {
            return [
                'id' => $doc->id,
                'type' => $doc->type,
                'name' => $this->getDocumentLabel($doc->type),
                'status' => $doc->status,
                'expiryDate' => $doc->expiry_date?->toIso8601String(),
                'url' => $this->fileUploadService->getUrl($doc->file_path),
                'uploadedAt' => $doc->created_at->toIso8601String(),
                'rejectionReason' => $doc->rejection_reason,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $documents,
        ]);
    }

    /**
     * Upload or replace document
     */
    public function upload(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'type' => 'required|in:license_front,license_back,vehicle_registration,insurance_certificate,profile_photo',
            'document' => 'required|file|mimes:jpg,jpeg,png,pdf|max:10240',
            'expiry_date' => 'nullable|date|after:today',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $driver = $request->user()->driver;

        if (!$driver) {
            return response()->json(['error' => 'Driver profile not found'], 404);
        }

        $file = $request->file('document');

        $folder = match($request->type) {
            'license_front' => 'licencias/frente',
            'license_back' => 'licencias/reverso',
            'vehicle_registration' => 'vehiculos/registro',
            'insurance_certificate' => 'vehiculos/seguro',
            'profile_photo' => 'fotos',
            default => 'documents',
        };

        $existing = $driver->documents()
            ->where('type', $request->type)
            ->first();

        if ($existing) {
            $path = $this->fileUploadService->update(
                $file,
                $existing->file_path,
                "drivers/{$driver->id}/{$folder}"
            );

            $existing->update([
                'file_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'file_size' => $file->getSize(),
                'mime_type' => $file->getMimeType(),
                'status' => 'pending',
                'expiry_date' => $request->expiry_date,
                'rejection_reason' => null,
            ]);

            $document = $existing;
        } else {
            $path = $this->fileUploadService->upload(
                $file,
                "drivers/{$driver->id}/{$folder}"
            );

            $document = DriverDocument::create([
                'driver_id' => $driver->id,
                'type' => $request->type,
                'file_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'file_size' => $file->getSize(),
                'mime_type' => $file->getMimeType(),
                'status' => 'pending',
                'expiry_date' => $request->expiry_date,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Documento subido correctamente',
            'data' => [
                'id' => $document->id,
                'type' => $document->type,
                'status' => $document->status,
                'url' => $this->fileUploadService->getUrl($document->file_path),
            ],
        ], 201);
    }

    /**
     * Delete document
     */
    public function destroy(Request $request, $id)
    {
        $driver = $request->user()->driver;

        if (!$driver) {
            return response()->json(['error' => 'Driver profile not found'], 404);
        }

        $document = $driver->documents()->findOrFail($id);

        $this->fileUploadService->delete($document->file_path);
        $document->delete();

        return response()->json([
            'success' => true,
            'message' => 'Documento eliminado',
        ]);
    }

    private function getDocumentLabel($type): string
    {
        return match($type) {
            'license_front' => 'Licencia de Conducir (Frente)',
            'license_back' => 'Licencia de Conducir (Reverso)',
            'vehicle_registration' => 'Registro de Vehículo',
            'insurance_certificate' => 'Certificado de Seguro',
            'profile_photo' => 'Foto de Perfil',
            default => 'Documento',
        };
    }
}
