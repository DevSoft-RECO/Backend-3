<?php

namespace App\Console\Commands;

// ==========================================
// === BACKUP SYSTEM ===
// Comando para procesar el respaldo en segundo plano y notificar a la Madre
// ==========================================

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BackupWorkerCommand extends Command
{
    protected $signature = 'db:backup-worker 
                            {--file= : Nombre del archivo de respaldo} 
                            {--callback= : URL de callback de la Madre} 
                            {--user= : ID del usuario que solicitó el respaldo} 
                            {--app= : Identificador de la app hija}';

    protected $description = 'Procesa el volcado de base de datos en background y notifica a la APP_MADRE.';

    public function handle()
    {
        $rawFilename = (string) $this->option('file');
        $filename = basename($rawFilename);
        $callbackUrl = (string) $this->option('callback');
        $userId = $this->option('user');
        $appKey = (string) $this->option('app');

        if ($filename === '' || $filename !== $rawFilename || !preg_match('/^[a-zA-Z0-9._-]+\.sql(\.gz)?$/', $filename)) {
            Log::error('BackupWorker: Nombre de archivo inválido.');
            $this->sendCallback($callbackUrl, $appKey, $filename, 'failed', $userId, 'Nombre de archivo inválido.');
            return self::FAILURE;
        }

        $dbName = (string) config('database.connections.mysql.database');
        $dbUser = (string) config('database.connections.mysql.username');
        $dbPass = (string) config('database.connections.mysql.password', '');
        $dbHost = (string) config('database.connections.mysql.host');
        $dbPort = (string) config('database.connections.mysql.port', '3306');

        $backupDir = storage_path('app/backups');
        $filePath = $backupDir . DIRECTORY_SEPARATOR . $filename;

        $mysqldumpPath = (string) (config('backups.mysqldump_path') ?? config('backups.pg_dump_path') ?? 'mysqldump');

        $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
        $binArg = escapeshellarg($mysqldumpPath);
        $hostArg = escapeshellarg($dbHost);
        $portArg = escapeshellarg($dbPort);
        $userArg = escapeshellarg($dbUser);
        $dbArg = escapeshellarg($dbName);
        $outArg = escapeshellarg($filePath);

        if ($isWindows) {
            $command = "{$binArg} -h {$hostArg} -P {$portArg} -u {$userArg} {$dbArg} > {$outArg}";
        } else {
            $command = "{$binArg} -h {$hostArg} -P {$portArg} -u {$userArg} {$dbArg} | gzip > {$outArg}";
        }

        Log::info("BackupWorker: Iniciando respaldo de base de datos hacia {$filename}");

        $output = [];
        $resultCode = null;
        $previousMysqlPwd = getenv('MYSQL_PWD');

        try {
            if ($dbPass !== '') {
                putenv("MYSQL_PWD={$dbPass}");
            }
            exec($command, $output, $resultCode);
        } finally {
            if ($previousMysqlPwd === false) {
                putenv('MYSQL_PWD');
            } else {
                putenv("MYSQL_PWD={$previousMysqlPwd}");
            }
        }

        if ($resultCode === 0 && file_exists($filePath)) {
            Log::info("BackupWorker: Respaldo generado con éxito: {$filename}");
            $size = filesize($filePath);
            $this->sendCallback($callbackUrl, $appKey, $filename, 'success', $userId, null, $size);
            return self::SUCCESS;
        }

        $errorMsg = "Error al ejecutar mysqldump. Código de salida: {$resultCode}";
        Log::error("BackupWorker: " . $errorMsg);
        $this->sendCallback($callbackUrl, $appKey, $filename, 'failed', $userId, $errorMsg);
        return self::FAILURE;
    }

    private function sendCallback($url, $appKey, $filename, $status, $userId, $error = null, $size = null)
    {
        $token = config('backups.token');
        if (!is_string($token) || $token === '') {
            Log::error('BackupWorker: BACKUP_MADRE_TOKEN no está configurado.');
            return;
        }
        $timestamp = time();

        $payloadData = [
            'app_key' => $appKey,
            'file' => $filename,
            'status' => $status,
            'user_id' => (int)$userId,
            'timestamp' => $timestamp,
            'error' => $error
        ];

        if ($size !== null) {
            $payloadData['size'] = $size;
        }

        $payload = json_encode($payloadData);

        // Firmar la petición de retorno para que la Madre sepa que es auténtica
        $signature = hash_hmac('sha256', $timestamp . $payload, $token);

        try {
            Log::info("BackupWorker: Enviando callback a la Madre: {$url}");
            $response = Http::withHeaders([
                'X-Signature' => $signature,
                'X-Timestamp' => $timestamp,
                'Content-Type' => 'application/json'
            ])->post($url, json_decode($payload, true));

            Log::info("BackupWorker: Respuesta de la Madre: " . $response->status());
        } catch (\Exception $e) {
            Log::error("BackupWorker: Error al enviar callback: " . $e->getMessage());
        }
    }
}
