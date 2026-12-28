<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

class DatabaseBackupService
{
    private const FORMAT_VERSION = 2;

    private const LEGACY_FORMAT_VERSION = 1;

    private const FILE_MAGIC = 'CHRISBK1';

    private const CHUNK_SIZE = 65536;

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly BackupFileArchiveService $fileArchiveService
    ) {}

    public function history(): array
    {
        $entries = [];

        foreach (glob($this->directory().DIRECTORY_SEPARATOR.'*.json') ?: [] as $path) {
            $id = basename($path, '.json');
            if (! Str::isUuid($id)) {
                continue;
            }

            try {
                $manifest = $this->readManifest($id);
                $backupPath = $this->backupPath($id);
                if (! is_file($backupPath) || filesize($backupPath) !== (int) $manifest['size_bytes']) {
                    $manifest['error'] = 'Encrypted backup file is missing or has an invalid size.';
                }
                $manifest['file_backup_status'] = ($manifest['version'] ?? null) === self::LEGACY_FORMAT_VERSION
                    ? 'database_only_legacy'
                    : 'complete';
                $manifest['file_count'] = (int) ($manifest['file_count'] ?? 0);
                $manifest['file_size_bytes'] = (int) ($manifest['file_size_bytes'] ?? 0);
                $manifest['verification_current'] = ! isset($manifest['error'])
                    && ! empty($manifest['verified_at'])
                    && Carbon::parse($manifest['verified_at'])->greaterThan(now('Asia/Manila')->subMinutes(15));
                $entries[] = $manifest;
            } catch (DecryptException|RuntimeException|\JsonException $exception) {
                Log::warning('A database backup manifest could not be authenticated.', [
                    'backup_id' => $id,
                    'exception' => $exception->getMessage(),
                ]);
                $entries[] = [
                    'id' => $id,
                    'error' => 'Backup metadata could not be authenticated or is malformed.',
                    'created_at' => null,
                ];
            }
        }

        usort($entries, fn (array $left, array $right) => strcmp(
            (string) ($right['created_at'] ?? ''),
            (string) ($left['created_at'] ?? '')
        ));

        $latestVerifiedId = null;
        foreach ($entries as $entry) {
            if (! isset($entry['error']) && ! empty($entry['verified_at'])) {
                $latestVerifiedId = $entry['id'];
                break;
            }
        }

        foreach ($entries as &$entry) {
            $id = $entry['id'] ?? null;
            $source = $entry['source'] ?? null;
            $entry['deletion_protection'] = match (true) {
                $source === 'pre_restore' => 'Safety backup protected',
                is_string($id) && $id === $latestVerifiedId => 'Newest verified backup protected',
                ! in_array($source, ['manual', 'scheduled'], true) => null,
                default => null,
            };
            $entry['deletable'] = is_string($id)
                && in_array($source, ['manual', 'scheduled'], true)
                && $id !== $latestVerifiedId
                && ! is_link($this->backupPath($id))
                && ! is_link($this->manifestPath($id));
        }
        unset($entry);

        return $entries;
    }

    public function create(string $source, ?User $actor = null): array
    {
        if (! in_array($source, ['manual', 'scheduled', 'pre_restore'], true)) {
            throw new RuntimeException('The requested backup source is not supported.');
        }

        return $this->withLock(fn () => $this->createUnlocked($source, $actor));
    }

    public function download(string $id): array
    {
        $manifest = $this->readManifest($id);
        $path = $this->backupPath($id);
        $ciphertextHash = is_file($path) ? hash_file('sha256', $path) : false;
        if (! is_file($path)
            || filesize($path) !== (int) $manifest['size_bytes']
            || ! is_string($ciphertextHash)
            || ! hash_equals((string) $manifest['ciphertext_sha256'], $ciphertextHash)) {
            throw new RuntimeException('The encrypted backup is unavailable or failed its integrity check.');
        }

        return [
            'path' => $path,
            'filename' => 'camalaniugan-hris-'.Carbon::parse($manifest['created_at'])->format('Ymd-His').'.hrisbak',
        ];
    }

    public function delete(string $id, User $actor): void
    {
        if (! $actor->isAdministrator()) {
            throw new RuntimeException('Only an administrator can delete a database backup.');
        }

        $this->withLock(function () use ($id, $actor): void {
            if (! Str::isUuid($id)) {
                throw new RuntimeException('The backup identifier is invalid.');
            }
            if (is_link($this->manifestPath($id))) {
                throw new RuntimeException('A symbolic link cannot be deleted as backup metadata.');
            }

            $manifest = $this->readManifest($id);
            if (! in_array($manifest['source'] ?? null, ['manual', 'scheduled'], true)) {
                throw new RuntimeException('Pre-restore safety backups are protected and cannot be deleted here.');
            }

            $latestVerified = collect($this->history())->first(
                fn (array $entry) => ! isset($entry['error']) && ! empty($entry['verified_at'])
            );
            if (($latestVerified['id'] ?? null) === $id) {
                throw new RuntimeException('The newest verified backup is protected from deletion.');
            }

            $backupPath = $this->backupPath($id);
            $manifestPath = $this->manifestPath($id);
            $this->assertManagedBackupFile($manifestPath);

            if (is_link($backupPath)) {
                throw new RuntimeException('A symbolic link cannot be deleted as a database backup.');
            }
            if (file_exists($backupPath)) {
                $this->assertManagedBackupFile($backupPath);
            }

            $this->removeBackupArtifacts($manifest, $actor, [
                'deleted_by' => $actor->id,
                'deletion_type' => 'individual',
            ]);
        });
    }

    public function restore(string $id, User $actor): array
    {
        return $this->withLock(function () use ($id, $actor): array {
            $manifest = $this->readManifest($id);
            if (empty($manifest['verified_at'])
                || Carbon::parse($manifest['verified_at'])->lessThan(now('Asia/Manila')->subMinutes(15))) {
                throw new RuntimeException('Verify the backup again before restoring it. Verification is valid for 15 minutes.');
            }

            return $this->restoreUnlocked($id, $actor);
        });
    }

    public function verify(string $id, ?User $actor = null): array
    {
        return $this->withLock(function () use ($id): array {
            $sqlPath = $this->temporaryPath('verify-');

            try {
                $manifest = $this->decryptToSql($id, $sqlPath);
                $manifest['verified_at'] = now('Asia/Manila')->toIso8601String();
                $this->writeEncryptedManifest($manifest, $this->manifestPath($id));
                $this->auditLogger->record('database_backup.verified', null, [
                    'backup_id' => $id,
                    'sha256' => $manifest['plaintext_sha256'],
                ]);

                return $manifest;
            } finally {
                $this->removeTemporaryFile($sqlPath);
            }
        });
    }

    public function schedulerState(): array
    {
        $path = $this->directory().DIRECTORY_SEPARATOR.'.scheduler-state';
        if (! is_file($path)) {
            return [];
        }
        if (is_link($path)) {
            throw new RuntimeException('The scheduler status file cannot be a symbolic link.');
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('The scheduler status could not be opened.');
        }

        try {
            if (! flock($handle, LOCK_SH)) {
                throw new RuntimeException('The scheduler status could not be locked for reading.');
            }
            $encrypted = stream_get_contents($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        if (! is_string($encrypted) || $encrypted === '') {
            return [];
        }

        try {
            $state = json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException $exception) {
            Log::warning('The private database backup scheduler status could not be authenticated.', [
                'exception' => $exception->getMessage(),
            ]);

            return ['monitoring_error' => 'Scheduler status could not be authenticated.'];
        }

        return is_array($state) ? $state : ['monitoring_error' => 'Scheduler status is malformed.'];
    }

    public function recordSchedulerHeartbeat(): void
    {
        $this->updateSchedulerState([
            'heartbeat_at' => now('Asia/Manila')->toIso8601String(),
        ]);
    }

    public function recordScheduledExecutionStart(): void
    {
        $this->updateSchedulerState([
            'last_execution_at' => now('Asia/Manila')->toIso8601String(),
            'last_result' => 'running',
            'last_failure_reason' => null,
        ]);
    }

    public function recordScheduledExecutionSuccess(array $manifest): void
    {
        $completedAt = now('Asia/Manila')->toIso8601String();
        $this->updateSchedulerState([
            'last_execution_at' => $completedAt,
            'last_success_at' => $completedAt,
            'last_result' => 'succeeded',
            'last_backup_id' => $manifest['id'],
            'last_failure_reason' => null,
        ]);
    }

    public function recordScheduledExecutionFailure(Throwable $exception): void
    {
        $failedAt = now('Asia/Manila')->toIso8601String();
        $reason = mb_substr(trim($exception->getMessage()) ?: 'The scheduled backup failed.', 0, 1000);
        $this->updateSchedulerState([
            'last_execution_at' => $failedAt,
            'last_failure_at' => $failedAt,
            'last_result' => 'failed',
            'last_failure_reason' => $reason,
        ]);
    }

    public function retentionPreview(int $retentionDays): array
    {
        if ($retentionDays < 1) {
            return [];
        }

        return $this->retentionCandidates($retentionDays);
    }

    public function pruneExpired(int $retentionDays, User $actor): array
    {
        if ($retentionDays < 1) {
            throw new RuntimeException('Backup retention is disabled. Save a retention period before deleting backups.');
        }

        return $this->withLock(function () use ($retentionDays, $actor): array {
            $deleted = [];
            foreach ($this->retentionCandidates($retentionDays) as $manifest) {
                $backupPath = $this->backupPath($manifest['id']);
                $manifestPath = $this->manifestPath($manifest['id']);
                $this->assertManagedBackupFile($backupPath);
                $this->assertManagedBackupFile($manifestPath);

                $this->removeBackupArtifacts($manifest, $actor, [
                    'retention_days' => $retentionDays,
                    'deleted_by' => $actor->id,
                    'deletion_type' => 'retention',
                ]);

                $deleted[] = $manifest['id'];
            }

            return $deleted;
        });
    }

    private function restoreUnlocked(string $id, User $actor): array
    {
        $restoreSql = $this->temporaryPath('restore-');
        $filesStageDirectory = $this->temporaryDirectory('restore-files-');
        $safetySql = null;
        $safetyBackup = null;
        $fileChanges = [];

        try {
            $manifest = $this->decryptToSql($id, $restoreSql, $filesStageDirectory);
            $safetyBackup = $this->createUnlocked('pre_restore', $actor);

            try {
                DB::purge();
                $this->importSql($restoreSql);
                $filesRestored = $this->fileArchiveService->restoreStagedFiles(
                    $filesStageDirectory,
                    $this->directory(),
                    $fileChanges
                );
                $this->auditLogger->record('database_backup.restored', null, [
                    'backup_id' => $id,
                    'safety_backup_id' => $safetyBackup['id'],
                    'sha256' => $manifest['plaintext_sha256'],
                    'file_count' => $manifest['file_count'] ?? 0,
                    'files_restored' => $filesRestored,
                ]);
            } catch (Throwable $restoreFailure) {
                $rollbackFailures = [];
                try {
                    $this->fileArchiveService->rollbackRestoredFiles($fileChanges);
                } catch (Throwable $fileRollbackFailure) {
                    $rollbackFailures[] = $fileRollbackFailure;
                }

                try {
                    $safetySql = $this->temporaryPath('rollback-');
                    $this->decryptToSql($safetyBackup['id'], $safetySql);
                    DB::purge();
                    $this->importSql($safetySql);
                } catch (Throwable $databaseRollbackFailure) {
                    $rollbackFailures[] = $databaseRollbackFailure;
                }

                if ($rollbackFailures !== []) {
                    $rollbackFailure = $rollbackFailures[0];
                    Log::critical('Database/file restore and automatic rollback both failed.', [
                        'backup_id' => $id,
                        'safety_backup_id' => $safetyBackup['id'],
                        'restore_error' => $restoreFailure->getMessage(),
                        'rollback_errors' => array_map(
                            fn (Throwable $failure): string => $failure->getMessage(),
                            $rollbackFailures
                        ),
                    ]);

                    throw new RuntimeException(
                        'Restore and automatic recovery both failed. Stop application use and initiate immediate HRIS recovery.',
                        0,
                        $rollbackFailure
                    );
                }

                $this->auditLogger->record('database_backup.restore_failed_rolled_back', null, [
                    'backup_id' => $id,
                    'safety_backup_id' => $safetyBackup['id'],
                ]);

                throw new RuntimeException(
                    'Restore failed. The database was recovered from a new safety backup and file changes were rolled back.',
                    0,
                    $restoreFailure
                );
            }

            $this->fileArchiveService->finalizeRestoredFiles($fileChanges);

            return [
                'backup' => $manifest,
                'safety_backup' => $safetyBackup,
                'files_restored' => $filesRestored,
            ];
        } finally {
            $this->removeTemporaryFile($restoreSql);
            if ($safetySql) {
                $this->removeTemporaryFile($safetySql);
            }
            $this->removeTemporaryDirectory($filesStageDirectory);
        }
    }

    private function removeBackupArtifacts(array $manifest, User $actor, array $context): void
    {
        $id = $manifest['id'];
        $backupPath = $this->backupPath($id);
        $manifestPath = $this->manifestPath($id);
        $backupWasPresent = file_exists($backupPath);
        $metadata = [
            'backup_id' => $id,
            'source' => $manifest['source'],
            'size_bytes' => $manifest['size_bytes'],
            ...$context,
        ];

        $this->auditLogger->record('database_backup.deletion_started', null, $metadata);
        $backupFileRemoved = false;

        try {
            if ($backupWasPresent) {
                if (! is_file($backupPath) || is_link($backupPath)) {
                    throw new RuntimeException('The selected encrypted backup is no longer a regular file.');
                }
                if (! unlink($backupPath)) {
                    throw new RuntimeException('The selected encrypted backup could not be removed.');
                }
                $backupFileRemoved = true;
            }
            if (! is_file($manifestPath) || is_link($manifestPath)) {
                throw new RuntimeException(
                    $backupFileRemoved
                        ? 'The backup file was removed, but its metadata could not be removed. Retry deletion to clean up the remaining entry.'
                        : 'The backup metadata could not be removed.'
                );
            }
            if (! unlink($manifestPath)) {
                throw new RuntimeException(
                    $backupFileRemoved
                        ? 'The backup file was removed, but its metadata could not be removed. Retry deletion to clean up the remaining entry.'
                        : 'The backup metadata could not be removed.'
                );
            }
        } catch (Throwable $exception) {
            try {
                $this->auditLogger->record('database_backup.deletion_failed', null, [
                    ...$metadata,
                    'backup_file_was_present' => $backupWasPresent,
                    'backup_file_removed' => $backupFileRemoved,
                    'metadata_removed' => false,
                    'failure' => mb_substr($exception->getMessage(), 0, 500),
                ]);
            } catch (Throwable $auditFailure) {
                Log::critical('Backup deletion failed and its failure audit event could not be recorded.', [
                    'backup_id' => $id,
                    'deletion_error' => $exception->getMessage(),
                    'audit_error' => $auditFailure->getMessage(),
                ]);
            }

            throw $exception;
        }

        try {
            $this->auditLogger->record('database_backup.deleted', null, [
                ...$metadata,
                'backup_file_was_present' => $backupWasPresent,
                'backup_file_removed' => $backupFileRemoved,
                'metadata_removed' => true,
            ]);
        } catch (Throwable $auditFailure) {
            Log::critical('Backup artifacts were removed but the completion audit event could not be recorded.', [
                'backup_id' => $id,
                'audit_error' => $auditFailure->getMessage(),
            ]);

            throw new RuntimeException(
                'The backup was deleted, but its completion audit event could not be recorded. Review the audit logs.',
                0,
                $auditFailure
            );
        }
    }

    private function createUnlocked(string $source, ?User $actor): array
    {
        $id = (string) Str::uuid();
        $sqlPath = $this->temporaryPath('dump-');
        $gzipPath = $this->temporaryPath('compressed-');
        $bundlePath = $this->temporaryPath('bundle-');
        $encryptedPath = $this->temporaryPath('encrypted-');
        $optionPath = null;
        $finalBackupPath = $this->backupPath($id);
        $finalManifestPath = $this->manifestPath($id);

        try {
            [$connection, $database] = $this->mysqlConnection();
            $this->assertDatabaseConnection($connection);
            $optionPath = $this->createClientOptionsFile($connection);
            $this->dumpDatabase($connection, $database, $optionPath, $sqlPath);
            $plaintextHash = $this->compressSql($sqlPath, $gzipPath);
            $bundle = $this->fileArchiveService->createBundle($gzipPath, $bundlePath, $this->directory());
            $this->encryptPayload($bundlePath, $encryptedPath);
            $this->verifyEncryptedBackupFile($encryptedPath, $bundlePath);

            $encryptedSize = filesize($encryptedPath);
            $encryptedHash = hash_file('sha256', $encryptedPath);
            $sqlSize = filesize($sqlPath);
            if (! is_int($encryptedSize)
                || ! is_string($encryptedHash)
                || ! is_int($sqlSize)
                || $encryptedSize < 1
                || $sqlSize < 1) {
                throw new RuntimeException('The verified database and uploaded-file backup could not be measured.');
            }

            $manifest = [
                'id' => $id,
                'version' => self::FORMAT_VERSION,
                'source' => $source,
                'created_at' => now()->toIso8601String(),
                'verified_at' => now('Asia/Manila')->toIso8601String(),
                'created_by' => $actor?->id,
                'database' => $database,
                'filename' => $id.'.hrisbak',
                'size_bytes' => $encryptedSize,
                'plaintext_size_bytes' => $sqlSize,
                'ciphertext_sha256' => $encryptedHash,
                'plaintext_sha256' => $plaintextHash,
                'bundle_size_bytes' => $bundle['bundle_size_bytes'],
                'bundle_sha256' => $bundle['bundle_sha256'],
                'database_gzip_size_bytes' => $bundle['database_gzip_size_bytes'],
                'database_gzip_sha256' => $bundle['database_gzip_sha256'],
                'file_count' => $bundle['file_count'],
                'file_size_bytes' => $bundle['file_size_bytes'],
                'file_manifest_sha256' => $bundle['file_manifest_sha256'],
            ];

            if (! rename($encryptedPath, $finalBackupPath)) {
                throw new RuntimeException('The encrypted database backup could not be saved.');
            }

            $this->writeEncryptedManifest($manifest, $finalManifestPath);
            $this->auditLogger->record('database_backup.created', null, [
                'backup_id' => $id,
                'source' => $source,
                'size_bytes' => $manifest['size_bytes'],
                'sha256' => $manifest['plaintext_sha256'],
            ]);

            return $manifest;
        } catch (Throwable $exception) {
            $this->removeTemporaryFile($finalBackupPath);
            $this->removeTemporaryFile($finalManifestPath);
            Log::error('Database backup creation failed.', [
                'backup_id' => $id,
                'source' => $source,
                'exception' => $exception->getMessage(),
            ]);
            throw $exception;
        } finally {
            $this->removeTemporaryFile($sqlPath);
            $this->removeTemporaryFile($gzipPath);
            $this->removeTemporaryFile($bundlePath);
            $this->removeTemporaryFile($encryptedPath);
            if ($optionPath) {
                $this->removeTemporaryFile($optionPath);
            }
        }
    }

    private function decryptToSql(string $id, string $sqlPath, ?string $filesStageRoot = null): array
    {
        $manifest = $this->readManifest($id);
        [, $activeDatabase] = $this->mysqlConnection();
        if (($manifest['database'] ?? null) !== $activeDatabase) {
            throw new RuntimeException(
                'The backup belongs to a different MySQL database and cannot be restored into this environment.'
            );
        }
        $encryptedPath = $this->backupPath($id);
        if (! is_file($encryptedPath)
            || filesize($encryptedPath) !== (int) $manifest['size_bytes']
            || ! hash_equals($manifest['ciphertext_sha256'], hash_file('sha256', $encryptedPath))) {
            throw new RuntimeException('The backup file failed its integrity check.');
        }

        $payloadPath = $this->temporaryPath('verified-payload-');
        $gzipPath = null;
        try {
            $this->decryptPayload($encryptedPath, $payloadPath);
            if (($manifest['version'] ?? null) === self::LEGACY_FORMAT_VERSION) {
                $gzipPath = $payloadPath;
            } else {
                $bundleSize = filesize($payloadPath);
                $bundleHash = hash_file('sha256', $payloadPath);
                if (! is_int($bundleSize)
                    || ! is_string($bundleHash)
                    || $bundleSize !== (int) $manifest['bundle_size_bytes']
                    || ! hash_equals($manifest['bundle_sha256'], $bundleHash)) {
                    throw new RuntimeException('The encrypted database and uploaded-file bundle failed its integrity check.');
                }

                $gzipPath = $this->temporaryPath('database-gzip-');
                $bundle = $this->fileArchiveService->inspectBundle(
                    $payloadPath,
                    $gzipPath,
                    $filesStageRoot,
                    $this->directory()
                );
                foreach ([
                    'file_count',
                    'file_size_bytes',
                    'file_manifest_sha256',
                    'database_gzip_size_bytes',
                    'database_gzip_sha256',
                ] as $field) {
                    if ($bundle[$field] !== $manifest[$field]) {
                        throw new RuntimeException('The complete backup manifest does not match its encrypted contents.');
                    }
                }
            }

            $plaintextHash = $this->decompressAndHash($gzipPath, $sqlPath);
            if (! hash_equals($manifest['plaintext_sha256'], $plaintextHash)
                || filesize($sqlPath) !== (int) $manifest['plaintext_size_bytes']) {
                throw new RuntimeException('The decrypted SQL dump failed its integrity check.');
            }

            return $manifest;
        } finally {
            $this->removeTemporaryFile($payloadPath);
            if (is_string($gzipPath) && $gzipPath !== $payloadPath) {
                $this->removeTemporaryFile($gzipPath);
            }
        }
    }

    private function mysqlConnection(): array
    {
        $connection = DB::connection();
        $configuration = $connection->getConfig();
        if (! is_array($configuration)
            || ! in_array($configuration['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Database backup and restore require an active MySQL connection.');
        }
        $database = $configuration['database'] ?? null;
        if (! is_string($database) || $database === '') {
            throw new RuntimeException('The active MySQL database name is not configured.');
        }

        return [$configuration, $database];
    }

    private function assertDatabaseConnection(array $connection): void
    {
        try {
            DB::connection()->getPdo();
        } catch (\PDOException $exception) {
            $host = (string) ($connection['host'] ?? '127.0.0.1');
            $port = (string) ($connection['port'] ?? 3306);
            Log::error('Laravel could not connect to the configured MySQL server for backup.', [
                'host' => $host,
                'port' => $port,
                'exception_class' => $exception::class,
                'error_code' => $exception->getCode(),
            ]);

            throw new RuntimeException(
                "Laravel could not connect to the configured MySQL server at {$host}:{$port}. Confirm MariaDB is running and the active database settings are correct.",
                0,
                $exception
            );
        }
    }

    private function createClientOptionsFile(array $connection): string
    {
        $path = $this->temporaryPath('mysql-');
        $username = $this->quoteOptionValue((string) ($connection['username'] ?? ''));
        $password = $this->quoteOptionValue((string) ($connection['password'] ?? ''));
        $content = "[client]\nuser={$username}\npassword={$password}\n";

        if (file_put_contents($path, $content, LOCK_EX) !== strlen($content)) {
            $this->removeTemporaryFile($path);
            throw new RuntimeException('Temporary MySQL client credentials could not be written.');
        }
        if (DIRECTORY_SEPARATOR !== '\\' && ! chmod($path, 0600)) {
            $this->removeTemporaryFile($path);
            throw new RuntimeException('Temporary MySQL client credentials could not be protected.');
        }

        return $path;
    }

    private function quoteOptionValue(string $value): string
    {
        return '"'.str_replace(
            ['\\', '"', "\r", "\n"],
            ['\\\\', '\\"', '\\r', '\\n'],
            $value
        ).'"';
    }

    private function dumpDatabase(array $connection, string $database, string $optionPath, string $sqlPath): void
    {
        $client = $this->resolveClientBinary(
            (string) config('hris_backup.mysqldump_binary', 'mysqldump'),
            'mysqldump_binary'
        );
        $process = new Process([
            $client,
            '--defaults-extra-file='.$optionPath,
            ...$this->clientConnectionArguments($connection),
            '--single-transaction',
            '--routines',
            '--triggers',
            '--events',
            '--hex-blob',
            '--no-tablespaces',
            '--default-character-set=utf8mb4',
            '--result-file='.$sqlPath,
            $database,
        ], null, $this->clientProcessEnvironment());
        $process->setTimeout((int) config('hris_backup.process_timeout', 3600));
        $this->runClientProcess($process, 'dump', $connection, $client);
        if (! $process->isSuccessful() || ! is_file($sqlPath) || filesize($sqlPath) === 0) {
            throw new RuntimeException('The MySQL dump client completed without producing a usable SQL backup.');
        }
    }

    private function importSql(string $sqlPath): void
    {
        [$connection, $database] = $this->mysqlConnection();
        $optionPath = $this->createClientOptionsFile($connection);
        $input = fopen($sqlPath, 'rb');
        if ($input === false) {
            $this->removeTemporaryFile($optionPath);
            throw new RuntimeException('The verified SQL dump could not be opened for restoration.');
        }

        try {
            $this->assertDatabaseConnection($connection);
            $client = $this->resolveClientBinary(
                (string) config('hris_backup.mysql_binary', 'mysql'),
                'mysql_binary'
            );
            $process = new Process([
                $client,
                '--defaults-extra-file='.$optionPath,
                ...$this->clientConnectionArguments($connection),
                '--default-character-set=utf8mb4',
                '--database='.$database,
            ], null, $this->clientProcessEnvironment());
            $process->setInput($input);
            $process->setTimeout((int) config('hris_backup.process_timeout', 3600));
            $this->runClientProcess($process, 'restore import', $connection, $client);
        } finally {
            fclose($input);
            $this->removeTemporaryFile($optionPath);
        }
    }

    private function clientConnectionArguments(array $connection): array
    {
        $socket = trim((string) ($connection['unix_socket'] ?? ''));
        if ($socket !== '') {
            return ['--socket='.$socket];
        }

        return [
            '--host='.(string) ($connection['host'] ?? '127.0.0.1'),
            '--port='.(string) ($connection['port'] ?? 3306),
            '--protocol=tcp',
        ];
    }

    private function clientProcessEnvironment(): ?array
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            return null;
        }

        $serverEnvironment = array_change_key_case($_SERVER, CASE_UPPER);
        $environment = [];
        foreach (['SYSTEMROOT', 'WINDIR', 'PATH', 'TEMP', 'TMP'] as $name) {
            $value = getenv($name);
            if ((! is_string($value) || $value === '') && isset($serverEnvironment[$name])) {
                $value = $serverEnvironment[$name];
            }
            if (is_string($value) && $value !== '') {
                $environment[$name === 'SYSTEMROOT' ? 'SystemRoot' : $name] = $value;
            }
        }

        if (! isset($environment['SystemRoot']) && isset($environment['WINDIR'])) {
            $environment['SystemRoot'] = $environment['WINDIR'];
        }
        if (! isset($environment['SystemRoot'])) {
            throw new RuntimeException('The Windows SYSTEMROOT environment variable is unavailable to the database client.');
        }

        return $environment;
    }

    private function resolveClientBinary(string $configuredBinary, string $configKey): string
    {
        $configuredBinary = trim($configuredBinary);
        if ($configuredBinary === '') {
            throw new RuntimeException("The database client setting [hris_backup.{$configKey}] is empty.");
        }

        if (str_contains($configuredBinary, '\\') || str_contains($configuredBinary, '/')) {
            $path = preg_match('~\A(?:[A-Za-z]:[\\\\/]|\\\\\\\\|/)~', $configuredBinary) === 1
                ? $configuredBinary
                : base_path($configuredBinary);
            if (is_file($path)) {
                return realpath($path) ?: $path;
            }

            throw new RuntimeException("The configured database client for [hris_backup.{$configKey}] does not exist.");
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            $xamppRoots = array_unique([
                defined('PHP_BINDIR') ? dirname(PHP_BINDIR) : '',
                dirname(base_path(), 2),
            ]);
            $clientName = pathinfo($configuredBinary, PATHINFO_EXTENSION) === ''
                ? $configuredBinary.'.exe'
                : $configuredBinary;

            foreach ($xamppRoots as $root) {
                if ($root === '') {
                    continue;
                }

                $candidate = $root.DIRECTORY_SEPARATOR.'mysql'.DIRECTORY_SEPARATOR.'bin'
                    .DIRECTORY_SEPARATOR.$clientName;
                if (is_file($candidate)) {
                    return realpath($candidate) ?: $candidate;
                }
            }
        }

        $resolved = (new ExecutableFinder)->find($configuredBinary);
        if (is_string($resolved) && is_file($resolved)) {
            return realpath($resolved) ?: $resolved;
        }

        throw new RuntimeException(
            "The database client [{$configuredBinary}] for [hris_backup.{$configKey}] could not be found. Configure its executable path or add it to PATH."
        );
    }

    private function runClientProcess(
        Process $process,
        string $operation,
        array $connection,
        string $client
    ): void {
        $host = (string) ($connection['host'] ?? '127.0.0.1');
        $port = (string) ($connection['port'] ?? 3306);

        try {
            $process->run();
        } catch (ProcessStartFailedException|ProcessTimedOutException $exception) {
            Log::error("MySQL database {$operation} client could not complete.", [
                'client' => $client,
                'host' => $host,
                'port' => $port,
                'exception_class' => $exception::class,
                'exception' => $exception->getMessage(),
                'stdout' => $this->sanitizeClientError($process->getOutput()),
                'stderr' => $this->sanitizeClientError($process->getErrorOutput()),
            ]);

            throw new RuntimeException(
                "The MySQL {$operation} client could not complete at {$host}:{$port}. Check the XAMPP client executable, MariaDB availability, and configured process timeout.",
                0,
                $exception
            );
        }

        if ($process->isSuccessful()) {
            return;
        }

        $stderr = $this->sanitizeClientError($process->getErrorOutput());
        $stdout = $this->sanitizeClientError($process->getOutput());
        $exitCode = $process->getExitCode();
        Log::error("MySQL database {$operation} client failed.", [
            'client' => $client,
            'host' => $host,
            'port' => $port,
            'exit_code' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ]);

        if (preg_match('/\b10106\b/', $stderr) === 1) {
            throw new RuntimeException(
                "The Windows Winsock provider failed to initialize (WSAEPROVIDERFAILEDINIT, 10106) while the MySQL {$operation} client was connecting to {$host}:{$port}. This does not establish that MariaDB is stopped; inspect the Windows socket provider configuration and child-process environment. Client detail: {$stderr}"
            );
        }

        if (preg_match('/\b2004\b/', $stderr) === 1) {
            throw new RuntimeException(
                "The MySQL {$operation} client could not create a TCP/IP socket for {$host}:{$port}. Check Windows socket initialization and the client process environment. Client detail: {$stderr}"
            );
        }

        if (preg_match('/\b10060\b/', $stderr) === 1) {
            throw new RuntimeException(
                "The MySQL {$operation} client timed out connecting to {$host}:{$port}. Check the MariaDB listener and network filtering. Client detail: {$stderr}"
            );
        }

        $diagnostic = $stderr !== '' ? $stderr : $stdout;
        $detail = $diagnostic !== '' ? ': '.$diagnostic : '.';
        throw new RuntimeException(
            "The MySQL {$operation} client failed with exit code ".($exitCode ?? 'unknown').$detail
        );
    }

    private function verifyEncryptedBackupFile(string $encryptedPath, string $originalPayloadPath): void
    {
        $verifiedCompressedPath = $this->temporaryPath('cipher-check-');

        try {
            $this->decryptPayload($encryptedPath, $verifiedCompressedPath);
            $originalHash = hash_file('sha256', $originalPayloadPath);
            $verifiedHash = hash_file('sha256', $verifiedCompressedPath);
            if (! is_string($originalHash)
                || ! is_string($verifiedHash)
                || ! hash_equals($originalHash, $verifiedHash)) {
                throw new RuntimeException('The encrypted backup failed its immediate integrity verification.');
            }
        } finally {
            $this->removeTemporaryFile($verifiedCompressedPath);
        }
    }

    private function sanitizeClientError(string $error): string
    {
        $sanitized = preg_replace(
            '/(?i)(password|passwd|pwd)\s*[=:]\s*(?:"[^"]*"|\S+)/',
            '$1=[redacted]',
            trim($error)
        );

        return mb_substr(is_string($sanitized) ? $sanitized : '', 0, 2000);
    }

    private function compressSql(string $sqlPath, string $gzipPath): string
    {
        $input = fopen($sqlPath, 'rb');
        $output = gzopen($gzipPath, 'wb6');
        if ($input === false || $output === false) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                gzclose($output);
            }
            throw new RuntimeException('The SQL dump could not be compressed.');
        }

        $hash = hash_init('sha256');
        try {
            while (! feof($input)) {
                $chunk = fread($input, self::CHUNK_SIZE);
                if ($chunk === false) {
                    throw new RuntimeException('The SQL dump could not be read for compression.');
                }
                if ($chunk === '') {
                    if (! feof($input)) {
                        throw new RuntimeException('The SQL dump stream stopped before reaching its end.');
                    }
                    break;
                }
                hash_update($hash, $chunk);
                if (gzwrite($output, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('The SQL dump could not be fully compressed.');
                }
            }
        } finally {
            fclose($input);
            gzclose($output);
        }

        return hash_final($hash);
    }

    private function encryptPayload(string $payloadPath, string $encryptedPath): void
    {
        $input = fopen($payloadPath, 'rb');
        $output = fopen($encryptedPath, 'wb');
        if ($input === false || $output === false) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            throw new RuntimeException('The complete backup payload could not be encrypted.');
        }

        try {
            $this->writeAll($output, self::FILE_MAGIC);
            $index = 0;
            while (! feof($input)) {
                $chunk = fread($input, self::CHUNK_SIZE);
                if ($chunk === false) {
                    throw new RuntimeException('The complete backup payload could not be read for encryption.');
                }
                if ($chunk === '') {
                    if (! feof($input)) {
                        throw new RuntimeException('The complete backup payload stopped unexpectedly.');
                    }
                    break;
                }

                $ciphertext = Crypt::encryptString(pack('N', $index).$chunk);
                $this->writeAll($output, pack('N', strlen($ciphertext)).$ciphertext);
                $index++;
            }
            if ($index === 0) {
                throw new RuntimeException('The complete backup payload is empty.');
            }
            $this->writeAll($output, pack('N', 0));
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    private function decryptPayload(string $encryptedPath, string $payloadPath): void
    {
        $input = fopen($encryptedPath, 'rb');
        $output = fopen($payloadPath, 'wb');
        if ($input === false || $output === false) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            throw new RuntimeException('The encrypted backup payload could not be opened.');
        }

        try {
            if ($this->readExact($input, strlen(self::FILE_MAGIC)) !== self::FILE_MAGIC) {
                throw new RuntimeException('The backup format is not supported.');
            }

            $expectedIndex = 0;
            while (true) {
                $lengthBytes = $this->readExact($input, 4);
                $length = unpack('Nlength', $lengthBytes)['length'];
                if ($length === 0) {
                    break;
                }
                if ($length > self::CHUNK_SIZE * 3) {
                    throw new RuntimeException('The encrypted backup contains an invalid chunk length.');
                }

                $ciphertext = $this->readExact($input, $length);
                $payload = Crypt::decryptString($ciphertext);
                if (strlen($payload) <= 4
                    || unpack('Nindex', substr($payload, 0, 4))['index'] !== $expectedIndex) {
                    throw new RuntimeException('The encrypted backup chunk sequence is invalid.');
                }
                $compressedChunk = substr($payload, 4);
                $this->writeAll($output, $compressedChunk);
                $expectedIndex++;
            }

            if ($expectedIndex === 0 || fread($input, 1) !== '') {
                throw new RuntimeException('The encrypted backup is empty or contains unexpected trailing data.');
            }
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    private function decompressAndHash(string $gzipPath, string $sqlPath): string
    {
        $input = gzopen($gzipPath, 'rb');
        $output = fopen($sqlPath, 'wb');
        if ($input === false || $output === false) {
            if (is_resource($input)) {
                gzclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            throw new RuntimeException('The verified backup could not be expanded as SQL.');
        }

        $hash = hash_init('sha256');
        $bytesWritten = 0;
        try {
            while (! gzeof($input)) {
                $chunk = gzread($input, self::CHUNK_SIZE);
                if ($chunk === false || ($chunk === '' && ! gzeof($input))) {
                    throw new RuntimeException('The backup compression stream is invalid.');
                }
                if ($chunk === '') {
                    continue;
                }
                $this->writeAll($output, $chunk);
                hash_update($hash, $chunk);
                $bytesWritten += strlen($chunk);
            }
        } finally {
            gzclose($input);
            fclose($output);
        }
        if ($bytesWritten === 0) {
            throw new RuntimeException('The verified backup contains no SQL data.');
        }

        return hash_final($hash);
    }

    private function writeEncryptedManifest(array $manifest, string $path): void
    {
        $encrypted = Crypt::encryptString(json_encode($manifest, JSON_THROW_ON_ERROR));
        $temporaryPath = $this->temporaryPath('manifest-');
        try {
            if (file_put_contents($temporaryPath, $encrypted, LOCK_EX) !== strlen($encrypted)
                || ! rename($temporaryPath, $path)) {
                throw new RuntimeException('Backup metadata could not be saved.');
            }
        } finally {
            $this->removeTemporaryFile($temporaryPath);
        }
    }

    private function readManifest(string $id): array
    {
        if (! Str::isUuid($id)) {
            throw new RuntimeException('The backup identifier is invalid.');
        }
        $path = $this->manifestPath($id);
        if (! is_file($path)) {
            throw new RuntimeException('The requested backup metadata is unavailable.');
        }

        $encrypted = file_get_contents($path);
        if (! is_string($encrypted)) {
            throw new RuntimeException('The requested backup metadata could not be read.');
        }
        $manifest = json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($manifest)
            || ($manifest['id'] ?? null) !== $id
            || ! in_array($manifest['version'] ?? null, [self::LEGACY_FORMAT_VERSION, self::FORMAT_VERSION], true)
            || ($manifest['filename'] ?? null) !== $id.'.hrisbak'
            || ! isset($manifest['created_at'], $manifest['size_bytes'], $manifest['ciphertext_sha256'], $manifest['plaintext_sha256'])) {
            throw new RuntimeException('The requested backup metadata is invalid.');
        }

        if (($manifest['version'] ?? null) === self::FORMAT_VERSION) {
            foreach (['bundle_size_bytes', 'database_gzip_size_bytes', 'file_count', 'file_size_bytes'] as $field) {
                if (! is_int($manifest[$field] ?? null) || $manifest[$field] < 0) {
                    throw new RuntimeException('The complete backup metadata is invalid.');
                }
            }
            foreach (['bundle_sha256', 'database_gzip_sha256', 'file_manifest_sha256'] as $field) {
                if (! is_string($manifest[$field] ?? null)
                    || preg_match('/\A[a-f0-9]{64}\z/', $manifest[$field]) !== 1) {
                    throw new RuntimeException('The complete backup metadata is invalid.');
                }
            }
        }

        return $manifest;
    }

    private function readExact($stream, int $length): string
    {
        $value = '';
        while (strlen($value) < $length && ! feof($stream)) {
            $chunk = fread($stream, $length - strlen($value));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $value .= $chunk;
        }
        if (strlen($value) !== $length) {
            throw new RuntimeException('The encrypted backup is truncated.');
        }

        return $value;
    }

    private function writeAll($stream, string $value): void
    {
        $offset = 0;
        while ($offset < strlen($value)) {
            $written = fwrite($stream, substr($value, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('A protected backup file could not be written completely.');
            }
            $offset += $written;
        }
    }

    private function withLock(callable $callback): mixed
    {
        $handle = fopen($this->directory().DIRECTORY_SEPARATOR.'.operation.lock', 'c');
        if ($handle === false) {
            throw new RuntimeException('The backup operation lock could not be opened.');
        }

        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Another backup or restore operation is already in progress.');
            }

            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function retentionCandidates(int $retentionDays): array
    {
        $entries = $this->history();
        $latestVerifiedId = null;
        foreach ($entries as $entry) {
            if (! isset($entry['error']) && ! empty($entry['verified_at'])) {
                $latestVerifiedId = $entry['id'];
                break;
            }
        }

        $cutoff = now('Asia/Manila')->subDays($retentionDays);
        $candidates = [];
        foreach ($entries as $entry) {
            if (isset($entry['error'])
                || ! in_array($entry['source'] ?? null, ['manual', 'scheduled'], true)
                || empty($entry['verified_at'])
                || ($entry['id'] ?? null) === $latestVerifiedId
                || empty($entry['created_at'])
                || Carbon::parse($entry['created_at'])->greaterThan($cutoff)) {
                continue;
            }

            $candidates[] = $entry;
        }

        return $candidates;
    }

    private function assertManagedBackupFile(string $path): void
    {
        if (is_link($path)) {
            throw new RuntimeException('Backup retention will not remove a symbolic link.');
        }

        $directory = $this->directory();
        $resolvedPath = realpath($path);
        if (! is_file($path)
            || $resolvedPath === false
            || ! str_starts_with(
                strtolower($resolvedPath),
                strtolower($directory.DIRECTORY_SEPARATOR)
            )) {
            throw new RuntimeException('A backup file is outside the protected backup directory or is unavailable.');
        }
    }

    private function updateSchedulerState(array $changes): void
    {
        $path = $this->directory().DIRECTORY_SEPARATOR.'.scheduler-state';
        if (is_link($path)) {
            throw new RuntimeException('The scheduler status file cannot be a symbolic link.');
        }

        $handle = fopen($path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('The scheduler status file could not be opened.');
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                throw new RuntimeException('The scheduler status file could not be locked for updating.');
            }

            rewind($handle);
            $encrypted = stream_get_contents($handle);
            $state = [];
            if (is_string($encrypted) && $encrypted !== '') {
                try {
                    $decoded = json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);
                } catch (DecryptException|\JsonException $exception) {
                    throw new RuntimeException('The private scheduler status could not be authenticated.', 0, $exception);
                }
                if (! is_array($decoded)) {
                    throw new RuntimeException('The private scheduler status is malformed.');
                }
                $state = $decoded;
            }

            $encoded = Crypt::encryptString(json_encode(array_merge($state, $changes), JSON_THROW_ON_ERROR));
            rewind($handle);
            if (! ftruncate($handle, 0)) {
                throw new RuntimeException('The scheduler status file could not be prepared for updating.');
            }
            $this->writeAll($handle, $encoded);
            if (! fflush($handle)) {
                throw new RuntimeException('The scheduler status could not be flushed to private storage.');
            }
            if (DIRECTORY_SEPARATOR !== '\\' && ! chmod($path, 0600)) {
                throw new RuntimeException('The scheduler status file permissions could not be restricted.');
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function directory(): string
    {
        $relativeDirectory = trim((string) config('hris_backup.directory', 'hris-backups'), '/\\');
        if ($relativeDirectory === ''
            || preg_match('~\A[A-Za-z0-9_-]+(?:[\\\\/][A-Za-z0-9_-]+)*\z~', $relativeDirectory) !== 1) {
            throw new RuntimeException('The database backup directory must be a protected relative path.');
        }

        $privateRoot = storage_path('app/private');
        if (is_link($privateRoot)) {
            throw new RuntimeException('The private application storage directory cannot be a symbolic link.');
        }
        if (! is_dir($privateRoot) && ! mkdir($privateRoot, 0700, true) && ! is_dir($privateRoot)) {
            throw new RuntimeException('The private application storage directory could not be created.');
        }
        $root = realpath($privateRoot);
        $directory = $privateRoot.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativeDirectory);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('The private database backup directory could not be created.');
        }
        if (DIRECTORY_SEPARATOR !== '\\' && ! chmod($directory, 0700)) {
            throw new RuntimeException('The private database backup directory permissions could not be restricted.');
        }
        $resolvedDirectory = realpath($directory);
        if ($root === false || $resolvedDirectory === false
            || ! str_starts_with(
                strtolower($resolvedDirectory.DIRECTORY_SEPARATOR),
                strtolower($root.DIRECTORY_SEPARATOR)
            )) {
            throw new RuntimeException('The database backup directory must remain inside private application storage.');
        }

        return $resolvedDirectory;
    }

    private function temporaryPath(string $prefix): string
    {
        $path = tempnam($this->directory(), $prefix);
        if ($path === false) {
            throw new RuntimeException('A temporary protected backup file could not be created.');
        }
        if (DIRECTORY_SEPARATOR !== '\\' && ! chmod($path, 0600)) {
            $this->removeTemporaryFile($path);
            throw new RuntimeException('A temporary protected backup file could not be secured.');
        }

        return $path;
    }

    private function temporaryDirectory(string $prefix): string
    {
        $path = $this->temporaryPath($prefix);
        if (! unlink($path) || ! mkdir($path, 0700)) {
            $this->removeTemporaryFile($path);
            throw new RuntimeException('A protected restore staging directory could not be created.');
        }
        if (DIRECTORY_SEPARATOR !== '\\' && ! chmod($path, 0700)) {
            $this->removeTemporaryDirectory($path);
            throw new RuntimeException('The protected restore staging directory permissions could not be restricted.');
        }

        return $path;
    }

    private function removeTemporaryDirectory(string $path): void
    {
        if (! is_dir($path) || is_link($path)) {
            return;
        }

        $root = realpath($this->directory());
        $resolvedPath = realpath($path);
        if (! is_string($root)
            || ! is_string($resolvedPath)
            || ! str_starts_with(
                strtolower($resolvedPath.DIRECTORY_SEPARATOR),
                strtolower($root.DIRECTORY_SEPARATOR)
            )) {
            throw new RuntimeException('A restore staging directory is outside protected backup storage.');
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($resolvedPath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $itemPath = $item->getPathname();
            if ($item->isLink() || $item->isFile()) {
                if (! unlink($itemPath)) {
                    Log::warning('A temporary restore file could not be removed.', [
                        'path_hash' => hash('sha256', $itemPath),
                    ]);
                }
            } elseif ($item->isDir() && ! rmdir($itemPath)) {
                Log::warning('A temporary restore directory could not be removed.', [
                    'path_hash' => hash('sha256', $itemPath),
                ]);
            }
        }
        if (! rmdir($resolvedPath)) {
            Log::warning('A temporary restore staging directory could not be removed.', [
                'path_hash' => hash('sha256', $resolvedPath),
            ]);
        }
    }

    private function backupPath(string $id): string
    {
        return $this->directory().DIRECTORY_SEPARATOR.$id.'.hrisbak';
    }

    private function manifestPath(string $id): string
    {
        return $this->directory().DIRECTORY_SEPARATOR.$id.'.json';
    }

    private function removeTemporaryFile(string $path): void
    {
        if (is_file($path) && ! unlink($path)) {
            Log::warning('A temporary database backup file could not be removed.', ['path' => $path]);
        }
    }
}
