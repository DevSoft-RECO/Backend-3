<?php

namespace App\Http\Controllers;

// ==========================================
// === BACKUP SYSTEM ===
// Controlador Interno de Respaldos para la Hija (Mercadeo)
// ==========================================

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class InternalBackupController extends Controller
{
    private function getBackupToken(): ?string
    {
        $token = config('backups.token');

        return is_string($token) && $token !== '' ? $token : null;
    }

    private function sanitizeBackupFilename(mixed $filename): ?string
    {
        if (!is_string($filename) || $filename === '') {
            return null;
        }

        $safeName = basename($filename);
        if ($safeName !== $filename || !preg_match('/^[a-zA-Z0-9._-]+\.sql(\.gz)?$/', $safeName)) {
            return null;
        }

        return $safeName;
    }

    /**
     * Inicia el proceso de backup en segundo plano.
     * POST /api/internal/backup
     */
    public function generate(Request $request)
    {
        try {
            $token = $this->getBackupToken();
            if (!$token) {
                Log::error("Backup Hija: Token de respaldo no configurado.");
                return response()->json(['error' => 'Configuración de respaldos incompleta.'], 500);
            }

            $signature = $request->header('X-Signature');
            $timestamp = $request->header('X-Timestamp');

            // 1. Validar expiración (máximo 5 minutos)
            if (abs(time() - (int)$timestamp) > 300) {
                return response()->json(['error' => 'Petición expirada.'], 403);
            }

            $callbackUrl = (string) $request->input('callback_url', '');
            $userId = (int) $request->input('user_id', 0);
            $appKey = (string) $request->input('app_key', '');

            // 2. Validar firma HMAC-SHA256
            $payload = json_encode([
                'timestamp' => (int)$timestamp,
                'callback_url' => $callbackUrl,
                'user_id' => $userId,
                'app_key' => $appKey,
            ]);

            $expectedSignature = hash_hmac('sha256', $timestamp . $payload, $token);

            if (!hash_equals($expectedSignature, (string)$signature)) {
                Log::error("Backup Hija: Firma no autorizada o manipulada.");
                return response()->json(['error' => 'No autorizado. Firma no coincide.'], 401);
            }

            // 3. Sanitizar parámetros antes de construir rutas o comandos OS
            if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $appKey)) {
                return response()->json(['error' => 'Identificador de aplicación inválido.'], 422);
            }

            $parsedCallback = parse_url($callbackUrl);
            if (
                !filter_var($callbackUrl, FILTER_VALIDATE_URL) ||
                !in_array(strtolower((string) ($parsedCallback['scheme'] ?? '')), ['http', 'https'], true)
            ) {
                return response()->json(['error' => 'URL de callback inválida.'], 422);
            }

            // 4. Preparar nombre de archivo
            $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
            $extension = $isWindows ? '.sql' : '.sql.gz';
            $filename = 'backup_' . $appKey . '_' . date('Ymd_His') . $extension;

            // Crear carpeta de respaldo si no existe
            $backupDir = storage_path('app/backups');
            if (!file_exists($backupDir)) {
                try {
                    mkdir($backupDir, 0755, true);
                } catch (\Exception $ex) {
                    Log::error("Backup Hija: No se pudo crear el directorio: " . $ex->getMessage());
                    return response()->json(['error' => 'Error al crear la carpeta de respaldos en storage.'], 500);
                }
            }

            // Limpieza de respaldos huérfanos anteriores (más de 1 hora de antigüedad)
            if (file_exists($backupDir)) {
                foreach (glob($backupDir . '/*') as $file) {
                    if (is_file($file) && (time() - filemtime($file) > 3600)) {
                        @unlink($file);
                    }
                }
            }

            // 5. Lanzar el Artisan Command en background con argumentos escapados
            $artisanPath = escapeshellarg(base_path('artisan'));
            $fileArg = escapeshellarg($filename);
            $callbackArg = escapeshellarg($callbackUrl);
            $userArg = escapeshellarg((string) $userId);
            $appArg = escapeshellarg($appKey);

            if ($isWindows) {
                if (!function_exists('popen')) {
                    return response()->json(['error' => 'La función popen está deshabilitada en php.ini.'], 500);
                }
                $phpBinary = PHP_BINARY;
                if (str_contains($phpBinary, 'php-cgi.exe')) {
                    $phpBinary = str_replace('php-cgi.exe', 'php.exe', $phpBinary);
                }
                $phpArg = escapeshellarg($phpBinary);
                $artisanCmd = "{$phpArg} {$artisanPath} db:backup-worker --file={$fileArg} --callback={$callbackArg} --user={$userArg} --app={$appArg}";
                pclose(popen("start /B {$artisanCmd}", "r"));
            } else {
                if (!function_exists('exec')) {
                    Log::error("Backup Hija: La función exec está deshabilitada en php.ini.");
                    return response()->json(['error' => 'La función exec() está deshabilitada en el servidor.'], 500);
                }
                $artisanCmd = "php {$artisanPath} db:backup-worker --file={$fileArg} --callback={$callbackArg} --user={$userArg} --app={$appArg}";
                exec("{$artisanCmd} > /dev/null 2>&1 &");
            }

            Log::info("Backup Hija: Tarea en segundo plano iniciada para {$filename}");

            return response()->json([
                'status' => 'success',
                'message' => 'Proceso de respaldo iniciado asíncronamente en la hija.'
            ], 202);

        } catch (\Throwable $e) {
            Log::error("Backup Hija: Excepción fatal: " . $e->getMessage());
            return response()->json([
                'error' => 'Error interno al iniciar el proceso de respaldo.'
            ], 500);
        }
    }

    /**
     * Endpoint para descargar el archivo.
     * GET /api/internal/download-backup
     */
    public function download(Request $request)
    {
        $token = $this->getBackupToken();
        if (!$token) {
            return response()->json(['error' => 'Configuración de respaldos incompleta.'], 500);
        }

        $rawFilename = $request->query('file');
        $timestamp = $request->query('timestamp');
        $signature = $request->query('signature');

        // 1. Validar expiración (máximo 15 minutos para iniciar la descarga)
        if (abs(time() - (int)$timestamp) > 900) {
            return response()->json(['error' => 'El enlace de descarga ha expirado.'], 403);
        }

        // 2. Validar firma HMAC-SHA256 de descarga
        $payload = json_encode([
            'file' => $rawFilename,
            'timestamp' => (int)$timestamp
        ]);

        $expectedSignature = hash_hmac('sha256', $timestamp . $payload, $token);

        if (!hash_equals($expectedSignature, (string)$signature)) {
            Log::error("Backup Hija: Intento de descarga con firma incorrecta.");
            return response()->json(['error' => 'Firma de descarga inválida.'], 401);
        }

        $filename = $this->sanitizeBackupFilename($rawFilename);
        if (!$filename) {
            return response()->json(['error' => 'Nombre de archivo inválido.'], 400);
        }

        $filePath = storage_path('app/backups') . DIRECTORY_SEPARATOR . $filename;

        if (!file_exists($filePath)) {
            Log::error("Backup Hija: Archivo no encontrado: {$filename}");
            return response()->json(['error' => 'El archivo solicitado ya no existe o ya fue descargado.'], 404);
        }

        Log::info("Backup Hija: Sirviendo descarga de {$filename}.");

        if (ob_get_level()) {
            ob_end_clean();
        }

        return response()->download($filePath, $filename, [
            'X-Accel-Buffering' => 'no'
        ]);
    }

    /**
     * Endpoint para eliminar físicamente un archivo de respaldo.
     * DELETE /api/internal/backup
     */
    public function deleteFile(Request $request)
    {
        $token = $this->getBackupToken();
        if (!$token) {
            return response()->json(['error' => 'Configuración de respaldos incompleta.'], 500);
        }

        $signature = $request->header('X-Signature');
        $timestamp = $request->header('X-Timestamp');
        $rawFilename = $request->input('file');

        // 1. Validar expiración (máximo 5 minutos)
        if (abs(time() - (int)$timestamp) > 300) {
            return response()->json(['error' => 'Petición expirada.'], 403);
        }

        // 2. Validar firma HMAC-SHA256
        $payload = json_encode([
            'file' => $rawFilename,
            'timestamp' => (int)$timestamp
        ]);

        $expectedSignature = hash_hmac('sha256', $timestamp . $payload, $token);

        if (!hash_equals($expectedSignature, (string)$signature)) {
            Log::error("Backup Hija: Intento de borrado con firma incorrecta.");
            return response()->json(['error' => 'No autorizado. Firma no coincide.'], 401);
        }

        $filename = $this->sanitizeBackupFilename($rawFilename);
        if (!$filename) {
            return response()->json(['error' => 'Nombre de archivo inválido.'], 400);
        }

        $filePath = storage_path('app/backups') . DIRECTORY_SEPARATOR . $filename;

        if (file_exists($filePath)) {
            @unlink($filePath);
            Log::info("Backup Hija: Archivo {$filename} eliminado a petición de la Madre.");
            return response()->json([
                'status' => 'success',
                'message' => 'Archivo eliminado correctamente.'
            ]);
        }

        return response()->json([
            'status' => 'error',
            'message' => 'El archivo no existe en el servidor de la hija.'
        ], 404);
    }
}
