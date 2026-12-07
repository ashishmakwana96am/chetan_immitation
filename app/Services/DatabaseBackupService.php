<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;

class DatabaseBackupService
{
    /**
     * Generate a .sql backup of the database and upload it to Google Drive.
     * The temporary local file is always deleted afterwards.
     *
     * @return string The uploaded backup file name.
     * @throws RuntimeException When the backup or the upload fails.
     */
    public function backupToGoogleDrive(): string
    {
        $connection = config('database.connections.' . config('database.default'));
        $fileName = 'Backup_' . now()->format('Y-m-d_H-i-s') . '.sql';

        $backupDir = storage_path('app' . DIRECTORY_SEPARATOR . 'backups');
        if (!is_dir($backupDir)) {
            mkdir($backupDir, 0755, true);
        }
        $filePath = $backupDir . DIRECTORY_SEPARATOR . $fileName;

        try {
            $this->generateBackup($filePath, $connection);

            try {
                app(GoogleDriveService::class)->uploadFile($filePath, $fileName);
            } catch (\Throwable $e) {
                Log::error('Google Drive backup upload failed: ' . $e->getMessage());
                throw new RuntimeException('Backup failed to upload to Google Drive: ' . $e->getMessage(), 0, $e);
            }
        } finally {
            // Delete the temporary local file immediately
            @unlink($filePath);
        }

        return $fileName;
    }

    /**
     * Write the database dump to $filePath (mysqldump, falling back to PHP PDO export).
     */
    protected function generateBackup(string $filePath, array $connection): void
    {
        $defaultMysqldump = (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN')
            ? 'C:\\xampp\\mysql\\bin\\mysqldump.exe'
            : 'mysqldump';
        $mysqldumpBin = env('MYSQLDUMP_PATH', $defaultMysqldump);

        $command = [
            $mysqldumpBin,
            '-h', $connection['host'],
            '-P', (string) ($connection['port'] ?? 3306),
            '-u', $connection['username'],
        ];
        if (!empty($connection['password'])) {
            $command[] = '-p' . $connection['password'];
        }
        $command[] = '--routines';
        $command[] = '--single-transaction';
        $command[] = '--result-file=' . $filePath;
        $command[] = $connection['database'];

        $env = array_merge($_ENV, $_SERVER, [
            'SystemRoot' => getenv('SystemRoot') ?: 'C:\\Windows',
            'PATH' => getenv('PATH') ?: 'C:\\Windows\\system32;C:\\Windows',
        ]);
        // Process env values must be scalars (CLI $_SERVER contains argv arrays)
        $env = array_filter($env, fn ($v) => is_scalar($v) || $v === null);

        $mysqldumpSuccess = false;
        try {
            $process = new Process($command, null, $env);
            $process->setTimeout(600);
            $process->run();
            if ($process->isSuccessful() && is_file($filePath) && filesize($filePath) > 0) {
                $mysqldumpSuccess = true;
            }
        } catch (\Throwable $e) {
            Log::warning('mysqldump binary execution unavailable or failed: ' . $e->getMessage() . '. Falling back to PHP PDO backup export.');
        }

        // PHP Fallback Export if mysqldump is not installed or enabled on hosting
        if (!$mysqldumpSuccess) {
            @unlink($filePath);
            try {
                $this->generatePhpPdoBackup($filePath, $connection);
            } catch (\Throwable $e) {
                Log::error('PHP PDO Database Backup fallback failed: ' . $e->getMessage());
                throw new RuntimeException('Backup failed: ' . $e->getMessage(), 0, $e);
            }
        }

        // Clean up "don't" / "don\'t" / "Don't" / "Don\'t" to prevent MySQL import issues
        try {
            $sqlContent = file_get_contents($filePath);
            $search = ["don\\'t", "don't", "Don\\'t", "Don't"];
            $replace = ["dont", "dont", "Dont", "Dont"];
            $sqlContent = str_replace($search, $replace, $sqlContent);
            file_put_contents($filePath, $sqlContent);
        } catch (\Throwable $e) {
            Log::error('Database backup content cleanup failed: ' . $e->getMessage());
        }
    }

    protected function generatePhpPdoBackup(string $filePath, array $connection): void
    {
        $host = $connection['host'];
        $port = $connection['port'] ?? 3306;
        $database = $connection['database'];
        $username = $connection['username'];
        $password = $connection['password'] ?? '';

        $dsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";
        $pdo = new \PDO($dsn, $username, $password, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4",
        ]);

        $handle = fopen($filePath, 'w');
        if (!$handle) {
            throw new \Exception("Could not open file {$filePath} for writing.");
        }

        fwrite($handle, "-- Chetan Imitation Database Backup (PHP PDO Exporter)\n");
        fwrite($handle, "-- Generated: " . date('Y-m-d H:i:s') . "\n");
        fwrite($handle, "SET FOREIGN_KEY_CHECKS=0;\n");
        fwrite($handle, "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n");
        fwrite($handle, "SET time_zone = \"+00:00\";\n\n");

        $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN, 0);

        foreach ($tables as $table) {
            fwrite($handle, "DROP TABLE IF EXISTS `{$table}`;\n");
            $createTableStmt = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(\PDO::FETCH_ASSOC);
            $createSql = $createTableStmt['Create Table'] ?? '';
            fwrite($handle, $createSql . ";\n\n");

            $rowsStmt = $pdo->query("SELECT * FROM `{$table}`");
            $rows = $rowsStmt->fetchAll(\PDO::FETCH_ASSOC);
            if (!empty($rows)) {
                $columns = array_keys($rows[0]);
                $colNames = '`' . implode('`, `', $columns) . '`';

                $chunks = array_chunk($rows, 100);
                foreach ($chunks as $chunk) {
                    $insertSql = "INSERT INTO `{$table}` ({$colNames}) VALUES\n";
                    $valueStrings = [];
                    foreach ($chunk as $row) {
                        $values = [];
                        foreach ($row as $val) {
                            if (is_null($val)) {
                                $values[] = 'NULL';
                            } else {
                                $values[] = $pdo->quote($val);
                            }
                        }
                        $valueStrings[] = '(' . implode(', ', $values) . ')';
                    }
                    $insertSql .= implode(",\n", $valueStrings) . ";\n";
                    fwrite($handle, $insertSql);
                }
                fwrite($handle, "\n");
            }
        }

        fwrite($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($handle);
    }
}
