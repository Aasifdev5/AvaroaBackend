<?php

    namespace App\Http\Controllers\Api\Auth;

    use App\Http\Controllers\Controller;
    use App\Models\Driver;
    use App\Models\DriverDocument;
    use App\Models\User;
    use App\Models\Vehicle;
    use App\Services\FileUploadService;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Hash;
    use Illuminate\Support\Facades\Validator;
    use Illuminate\Validation\Rule;

    class RegistrationController extends Controller
    {
        protected $fileUploadService;

        public function __construct(FileUploadService $fileUploadService)
        {
            $this->fileUploadService = $fileUploadService;
        }

        /**
         * Step 1: Register personal info
         */
        public function registerPersonalInfo(Request $request)
        {
            $validator = Validator::make($request->all(), [
                'full_name' => 'required|string|max:255',
                'email' => 'required|email|unique:users,email',
                'phone' => 'required|string|min:8|max:20',
                'password' => 'required|string|min:6',
            ], [
                'full_name.required' => 'El nombre completo es requerido',
                'email.required' => 'El correo electrónico es requerido',
                'email.email' => 'El correo electrónico no es válido',
                'email.unique' => 'Este correo ya está registrado',
                'phone.required' => 'El teléfono es requerido',
                'phone.min' => 'El teléfono debe tener al menos 8 dígitos',
                'phone.unique' => 'Este teléfono ya está registrado',
                'password.required' => 'La contraseña es requerida',
                'password.min' => 'La contraseña debe tener al menos 6 caracteres',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation error',
                    'errors' => $validator->errors(),
                ], 422);
            }

            try {
                DB::beginTransaction();

                // Create user
                $user = User::create([
                    'name' => $request->full_name,
                    'email' => $request->email,
                    'whatsapp_number' => "591" . $request->phone,
                    'password' => Hash::make($request->password),
                    'role' => 'driver',
                    'account_type' => 'driver',
                    'is_active' => false, // Inactive until verified
                ]);

                // Create driver profile (pending status)
                $driver = Driver::create([
                    'user_id' => $user->id,
                    'status' => 'offline',
                    'is_verified' => 0,
                    'is_online' => false,
                    'score' => 5.00,
                    'acceptance_rate' => 100.00,
                ]);

                // Generate temporary token for continuing registration
                $token = $user->createToken('registration', ['driver:register'])->plainTextToken;

                DB::commit();

                return response()->json([
                    'success' => true,
                    'message' => 'Información personal guardada',
                    'data' => [
                        'user_id' => $user->id,
                        'driver_id' => $driver->id,
                        'registration_token' => $token,
                        'next_step' => 'vehicle_info',
                    ],
                ], 201);
            } catch (\Exception $e) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Error al guardar la información',
                    'error' => $e->getMessage(),
                ], 500);
            }
        }

        /**
         * Step 2: Register vehicle info
         */
        public function registerVehicleInfo(Request $request)
        {
            $validator = Validator::make($request->all(), [
                'driver_id' => 'required|exists:drivers,id',
                'vehicle_type' => ['required', Rule::in(['Moto', 'Torito', 'Automóvil', 'Vagoneta', 'Minivan', 'Camioneta', 'Bicicleta'])],
                'license_plate' => 'required|string|max:20|unique:vehicles,plate_number',
                'vehicle_model' => 'required|string|max:255',
                'vehicle_year' => 'required|integer|min:1990|max:' . (date('Y') + 1),
            ], [
                'vehicle_type.required' => 'El tipo de vehículo es requerido',
                'license_plate.required' => 'La placa es requerida',
                'license_plate.unique' => 'Esta placa ya está registrada',
                'vehicle_model.required' => 'El modelo es requerido',
                'vehicle_year.required' => 'El año es requerido',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation error',
                    'errors' => $validator->errors(),
                ], 422);
            }

            try {
                DB::beginTransaction();

                $driver = Driver::findOrFail($request->driver_id);

                // Map Spanish vehicle types to DB enum values
                $typeMapping = [
                    'Moto' => 'moto',
                    'Torito' => 'torito',
                    'Automóvil' => 'automovil',
                    'Vagoneta' => 'vagoneta',
                    'Minivan' => 'minivan',
                    'Camioneta' => 'camioneta',
                    'Bicicleta' => 'bicicleta',
                ];

                // Create vehicle
                $vehicle = Vehicle::create([
                    'driver_id' => $driver->id,
                    'plate_number' => strtoupper($request->license_plate),
                    'type' => $typeMapping[$request->vehicle_type],
                    'model' => $request->vehicle_model,
                    'year' => $request->vehicle_year,
                    'capacity_weight' => $this->getDefaultCapacityWeight($request->vehicle_type),
                    'capacity_volume' => $this->getDefaultCapacityVolume($request->vehicle_type),
                ]);

                // Update driver license number if provided
                if ($request->has('license_number')) {
                    $driver->update(['license_number' => $request->license_number]);
                }

                DB::commit();

                return response()->json([
                    'success' => true,
                    'message' => 'Información del vehículo guardada',
                    'data' => [
                        'vehicle_id' => $vehicle->id,
                        'next_step' => 'documents',
                    ],
                ], 200);
            } catch (\Exception $e) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Error al guardar la información del vehículo',
                    'error' => $e->getMessage(),
                ], 500);
            }
        }

        /**
         * Step 3: Upload documents and complete registration
         */
        public function uploadDocuments(Request $request)
        {
            $validator = Validator::make($request->all(), [
                'driver_id' => 'required|exists:drivers,id',
                'drivers_license_front' => 'required|file|mimes:jpg,jpeg,png,pdf|max:10240',
                'drivers_license_back' => 'required|file|mimes:jpg,jpeg,png,pdf|max:10240',
                'vehicle_registration' => 'required|file|mimes:jpg,jpeg,png,pdf|max:10240',
                'insurance_certificate' => 'required|file|mimes:jpg,jpeg,png,pdf|max:10240',
            ], [
                'drivers_license_front.required' => 'Foto frontal de licencia requerida',
                'drivers_license_back.required' => 'Foto trasera de licencia requerida',
                'vehicle_registration.required' => 'Registro vehicular requerido',
                'insurance_certificate.required' => 'Certificado de seguro requerido',
                '*.mimes' => 'El archivo debe ser imagen (JPG, PNG) o PDF',
                '*.max' => 'El archivo no debe exceder 10MB',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation error',
                    'errors' => $validator->errors(),
                ], 422);
            }

            try {
                DB::beginTransaction();

                $driver = Driver::with('user')->findOrFail($request->driver_id);
                $documentIds = [];

                // Upload license front
                $frontDoc = $this->uploadDocument(
                    $request->file('drivers_license_front'),
                    $driver->id,
                    'license_front',
                    'licencias/frente'
                );
                $documentIds[] = $frontDoc->id;

                // Upload license back
                $backDoc = $this->uploadDocument(
                    $request->file('drivers_license_back'),
                    $driver->id,
                    'license_back',
                    'licencias/reverso'
                );
                $documentIds[] = $backDoc->id;

                // Upload vehicle registration
                $regDoc = $this->uploadDocument(
                    $request->file('vehicle_registration'),
                    $driver->id,
                    'vehicle_registration',
                    'vehiculos/registro'
                );
                $documentIds[] = $regDoc->id;

                // Upload insurance certificate
                $insDoc = $this->uploadDocument(
                    $request->file('insurance_certificate'),
                    $driver->id,
                    'insurance_certificate',
                    'vehiculos/seguro'
                );
                $documentIds[] = $insDoc->id;

                // Update vehicle with document references
                if ($driver->vehicle) {
                    $driver->vehicle->update(['documents' => $documentIds]);
                }

                // Update driver status to under_review
                $driver->update(['status' => 'offline','approval_status' => 'under_review']);

                // Revoke registration token and create auth token (inactive until approved)
                $driver->user->tokens()->delete();
                $authToken = $driver->user->createToken('auth', ['driver:pending'])->plainTextToken;

                DB::commit();

                return response()->json([
                    'success' => true,
                    'message' => 'Solicitud enviada exitosamente',
                    'data' => [
                        'driver_id' => $driver->id,
                        'status' => 'under_review',
                        'auth_token' => $authToken,
                        'message' => 'Su documentación está siendo revisada. Le notificaremos en 24-48 horas.',
                    ],
                ], 200);
            } catch (\Exception $e) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Error al subir documentos',
                    'error' => $e->getMessage(),
                ], 500);
            }
        }

        /**
         * Check registration status
         */
        public function checkStatus($driverId)
        {
            $driver = Driver::with(['user', 'vehicles', 'documents'])->findOrFail($driverId);

            $documents = $driver->documents->map(function ($doc) {
                return [
                    'id' => $doc->id,
                    'type' => $doc->type,
                    'status' => $doc->status,
                    'url' => $doc->file_url,
                    'expiry_date' => $doc->expiry_date,
                ];
            });

            return response()->json([
                'success' => true,
                'data' => [
                    'driver_id' => $driver->id,
                    'status' => $driver->status,
                    'is_active' => $driver->user->is_active,
                    'documents' => $documents,
                    'can_login' => in_array($driver->status, ['available', 'busy', 'offline']),
                    'message' => $this->getStatusMessage($driver->status),
                ],
            ]);
        }

        /**
         * Helper: Upload single document
         */
        private function uploadDocument($file, $driverId, $type, $folder)
{
    // ⚠️ CRITICAL: Get file metadata BEFORE upload (temp file gets deleted after move)
    $originalName = $file->getClientOriginalName();
    $fileSize = $file->getSize();        // Get size NOW before upload
    $mimeType = $file->getMimeType();    // Get mime NOW before upload

    // Check if document already exists
    $existing = DriverDocument::where('driver_id', $driverId)
        ->where('type', $type)
        ->first();

    if ($existing) {
        // Update existing
        $path = $this->fileUploadService->update(
            $file,
            $existing->file_path,
            "drivers/{$driverId}/{$folder}"
        );

        $existing->update([
            'file_path' => $path,
            'original_name' => $originalName,
            'file_size' => $fileSize,      // Use stored value, not $file->getSize()
            'mime_type' => $mimeType,
            'status' => 'pending',
        ]);

        return $existing;
    }

    // New upload
    $path = $this->fileUploadService->upload(
        $file,
        "drivers/{$driverId}/{$folder}"
    );

    return DriverDocument::create([
        'driver_id' => $driverId,
        'type' => $type,
        'file_path' => $path,
        'original_name' => $originalName,
        'file_size' => $fileSize,          // Use stored value
        'mime_type' => $mimeType,
        'status' => 'pending',
    ]);
}

        /**
         * Helper: Get default capacity by vehicle type
         */
        private function getDefaultCapacityWeight($type)
        {
            $weights = [
                'Bicicleta' => 20,
                'Moto' => 50,
                'Torito' => 200,
                'Automóvil' => 300,
                'Vagoneta' => 500,
                'Minivan' => 600,
                'Camioneta' => 1000,
            ];
            return $weights[$type] ?? 300;
        }

        private function getDefaultCapacityVolume($type)
        {
            $volumes = [
                'Bicicleta' => 0.1,
                'Moto' => 0.2,
                'Torito' => 1.0,
                'Automóvil' => 2.0,
                'Vagoneta' => 3.0,
                'Minivan' => 4.0,
                'Camioneta' => 5.0,
            ];
            return $volumes[$type] ?? 2.0;
        }

        /**
         * Helper: Get status message
         */
        private function getStatusMessage($status)
        {
            $messages = [
                'pending' => 'Pendiente de completar registro',
                'under_review' => 'Documentos en revisión. Espere 24-48 horas.',
                'available' => 'Cuenta activa. Puede comenzar a recibir pedidos.',
                'busy' => 'Cuenta activa. Actualmente en entrega.',
                'offline' => 'Cuenta activa. Está desconectado.',
                'suspended' => 'Cuenta suspendida. Contacte soporte.',
            ];
            return $messages[$status] ?? 'Estado desconocido';
        }
    }
