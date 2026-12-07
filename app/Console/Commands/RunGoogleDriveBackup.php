<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\ActivityLogger;
use App\Services\DatabaseBackupService;
use App\Services\GoogleDriveService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RunGoogleDriveBackup extends Command
{
    protected $signature = 'backup:google-drive';

    protected $description = 'Generate a database backup (.sql) and upload it to the connected Google Drive';

    public function handle(DatabaseBackupService $backupService): int
    {
        // Skip silently when no Google Drive account is connected in Settings
        if (!Setting::getValue('google_drive_oauth_token')) {
            $this->info('Google Drive is not connected. Scheduled backup skipped.');
            return self::SUCCESS;
        }

        try {
            if (!app(GoogleDriveService::class)->isConnected()) {
                throw new \RuntimeException('Google Drive authorization expired. Please reconnect Google Drive in Settings.');
            }

            $fileName = $backupService->backupToGoogleDrive();
        } catch (\Throwable $e) {
            $msg = 'Scheduled Google Drive backup failed: ' . $e->getMessage();
            Log::error($msg);
            $this->error($msg);
            return self::FAILURE;
        }

        ActivityLogger::log('Settings', 'export', null, null, null, 'Database backup taken successfully.');
        $this->info('Backup uploaded to Google Drive: ' . $fileName);

        return self::SUCCESS;
    }
}
