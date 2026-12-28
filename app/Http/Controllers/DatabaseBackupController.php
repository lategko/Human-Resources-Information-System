<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Services\DatabaseBackupSchedule;
use App\Services\DatabaseBackupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class DatabaseBackupController extends Controller
{
    public function store(Request $request, DatabaseBackupService $backupService): RedirectResponse
    {
        try {
            $manifest = $backupService->create('manual', $request->user());
        } catch (Throwable $exception) {
            Log::error('Manual HRIS database backup failed.', ['exception' => $exception->getMessage()]);

            return back()->with('error', 'The manual backup could not be completed: '.$exception->getMessage());
        }

        return back()->with(
            'success',
            'Encrypted and integrity-verified backup created on '.\Illuminate\Support\Carbon::parse($manifest['created_at'])
                ->timezone('Asia/Manila')->format('M j, Y g:i A')
                .' ('.number_format($manifest['size_bytes'] / 1048576, 2).' MB).'
                .' Includes '.number_format((int) ($manifest['file_count'] ?? 0)).' uploaded file(s).'
        );
    }

    public function updateSchedule(Request $request, DatabaseBackupSchedule $backupSchedule): RedirectResponse
    {
        $settings = $request->validate([
            'enabled' => ['required', 'boolean'],
            'frequency' => ['required', Rule::in(['daily', 'weekly', 'monthly'])],
            'time' => ['required', 'date_format:H:i'],
            'weekday' => ['required', 'integer', 'between:1,7'],
            'month_day' => ['required', 'integer', 'between:1,28'],
            'retention_days' => ['required', Rule::in([0, 7, 14, 30, 60, 90, 180, 365])],
        ]);
        $backupSchedule->save($settings, $request->user());

        return back()->with('success', 'Automatic backup schedule and retention settings were saved.');
    }

    public function verify(
        Request $request,
        string $backup,
        DatabaseBackupService $backupService
    ): RedirectResponse {
        try {
            $manifest = $backupService->verify($backup, $request->user());
        } catch (Throwable $exception) {
            Log::warning('A database backup verification request failed.', [
                'backup_id' => $backup,
                'exception' => $exception->getMessage(),
            ]);

            return back()->with('error', 'Backup verification failed: '.$exception->getMessage());
        }

        $components = ($manifest['version'] ?? null) === 1
            ? 'Database backup integrity verified'
            : 'Database and uploaded-file backup integrity verified';

        return back()->with(
            'success',
            $components.' on '.\Illuminate\Support\Carbon::parse($manifest['verified_at'])
                ->timezone('Asia/Manila')->format('M j, Y g:i A').'.'
        );
    }

    public function prune(
        Request $request,
        DatabaseBackupSchedule $backupSchedule,
        DatabaseBackupService $backupService
    ): RedirectResponse {
        $retentionDays = $backupSchedule->settings()['retention_days'];
        if ($retentionDays < 1) {
            return back()->with('warning', 'Choose and save a retention period before reviewing expired backups.');
        }

        try {
            $deleted = $backupService->pruneExpired($retentionDays, $request->user());
        } catch (Throwable $exception) {
            Log::error('Expired HRIS database backup cleanup failed.', ['exception' => $exception->getMessage()]);

            return back()->with('error', 'Expired backups could not be safely removed: '.$exception->getMessage());
        }

        return back()->with(
            'success',
            count($deleted).' expired verified backup(s) removed. The latest verified backup and pre-restore safety backups were retained.'
        );
    }

    public function download(
        string $backup,
        DatabaseBackupService $backupService,
        AuditLogger $auditLogger
    ): StreamedResponse {
        $download = $backupService->download($backup);
        $auditLogger->record('database_backup.downloaded', null, ['backup_id' => $backup]);
        $path = $download['path'];

        return response()->streamDownload(function () use ($path) {
            $stream = fopen($path, 'rb');
            if ($stream === false) {
                throw new \RuntimeException('The encrypted backup could not be opened for download.');
            }

            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $download['filename'], [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function delete(
        Request $request,
        string $backup,
        DatabaseBackupService $backupService
    ): RedirectResponse {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        try {
            $backupService->delete($backup, $request->user());
        } catch (Throwable $exception) {
            Log::warning('A database backup deletion request failed.', [
                'backup_id' => $backup,
                'exception' => $exception->getMessage(),
            ]);

            return back()->with('error', 'The selected backup could not be deleted: '.$exception->getMessage());
        }

        return back()->with('success', 'The selected backup and its metadata were deleted.');
    }

    public function restore(
        Request $request,
        string $backup,
        DatabaseBackupService $backupService
    ): RedirectResponse {
        $request->validate([
            'password' => ['required', 'current_password'],
            'confirmation' => ['required', 'string', Rule::in(['RESTORE'])],
        ]);

        set_time_limit(0);
        $maintenanceEnabled = false;

        try {
            if (Artisan::call('down', ['--retry' => 60]) !== 0) {
                throw new \RuntimeException('The application could not enter maintenance mode. The database was not changed.');
            }
            $maintenanceEnabled = true;
            $restoration = $backupService->restore($backup, $request->user());
        } catch (Throwable $exception) {
            Log::error('HRIS database restore request failed.', [
                'backup_id' => $backup,
                'exception' => $exception->getMessage(),
            ]);

            return back()->with('error', 'Backup restoration failed: '.$exception->getMessage());
        } finally {
            if ($maintenanceEnabled) {
                Artisan::call('up');
            }
        }

        if (($restoration['backup']['version'] ?? null) === 1) {
            return back()->with(
                'warning',
                'The database was restored from a legacy database-only backup. Uploaded files were not included and existing files were preserved.'
            );
        }

        return back()->with(
            'success',
            'Database and '.number_format((int) ($restoration['files_restored'] ?? 0))
                .' uploaded file(s) restored. A pre-restore safety backup was also created; unrelated existing files were preserved.'
        );
    }
}
