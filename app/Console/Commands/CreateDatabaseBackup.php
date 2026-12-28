<?php

namespace App\Console\Commands;

use App\Services\DatabaseBackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class CreateDatabaseBackup extends Command
{
    protected $signature = 'hris:backup {--source=scheduled}';

    protected $description = 'Create an encrypted private backup of the HRIS database and uploaded files';

    public function handle(DatabaseBackupService $backupService): int
    {
        $source = (string) $this->option('source');

        try {
            if ($source === 'scheduled') {
                $backupService->recordScheduledExecutionStart();
            }

            $manifest = $backupService->create($source);

            if ($source === 'scheduled') {
                $backupService->recordScheduledExecutionSuccess($manifest);
            }
        } catch (Throwable $exception) {
            if ($source === 'scheduled') {
                try {
                    $backupService->recordScheduledExecutionFailure($exception);
                } catch (Throwable $monitoringFailure) {
                    report($monitoringFailure);
                }
                Log::error('Scheduled HRIS database backup failed.', [
                    'exception_class' => $exception::class,
                    'reason' => $exception->getMessage(),
                ]);
            }
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Encrypted database and uploaded-file backup created: '.$manifest['id']);

        return self::SUCCESS;
    }
}
