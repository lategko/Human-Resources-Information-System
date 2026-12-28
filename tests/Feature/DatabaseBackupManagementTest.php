<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\BackupFileArchiveService;
use App\Services\DatabaseBackupSchedule;
use App\Services\DatabaseBackupService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class DatabaseBackupManagementTest extends TestCase
{
    use RefreshDatabase;

    private string $backupDirectory;

    private string $backupDirectoryName;

    protected function setUp(): void
    {
        parent::setUp();

        $this->backupDirectoryName = 'backup-management-tests-'.Str::uuid();
        $this->backupDirectory = storage_path('app/private/'.$this->backupDirectoryName);
        config(['hris_backup.directory' => $this->backupDirectoryName]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if (is_dir($this->backupDirectory)) {
            foreach (new \FilesystemIterator($this->backupDirectory) as $file) {
                if ($file->isFile() || $file->isLink()) {
                    unlink($file->getPathname());
                }
            }
            rmdir($this->backupDirectory);
        }

        parent::tearDown();
    }

    public function test_schedule_settings_support_daily_weekly_monthly_and_retention(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin)->put(route('settings.system.backups.schedule'), [
            'enabled' => '1',
            'frequency' => 'weekly',
            'time' => '14:30',
            'weekday' => 5,
            'month_day' => 28,
            'retention_days' => 30,
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('system_settings', ['key' => 'database_backup_schedule']);
        $settings = app(DatabaseBackupSchedule::class)->settings();
        $this->assertSame('weekly', $settings['frequency']);
        $this->assertSame('14:30', $settings['time']);
        $this->assertSame('Asia/Manila', $settings['timezone']);
        $this->assertSame(30, $settings['retention_days']);
    }

    public function test_next_run_calculation_handles_daily_weekly_and_monthly_schedules(): void
    {
        $schedule = app(DatabaseBackupSchedule::class);
        $reference = Carbon::parse('2026-12-10 14:29:00', 'Asia/Manila');
        $base = [
            'enabled' => true,
            'time' => '14:30',
            'timezone' => 'Asia/Manila',
            'weekday' => 5,
            'month_day' => 1,
            'retention_days' => 0,
        ];

        SystemSetting::updateOrCreate(['key' => 'database_backup_schedule'], [
            'value' => [...$base, 'frequency' => 'daily'],
        ]);
        $this->assertSame('2026-12-10 14:30', $schedule->nextRunAt($reference)?->format('Y-m-d H:i'));

        SystemSetting::updateOrCreate(['key' => 'database_backup_schedule'], [
            'value' => [...$base, 'frequency' => 'weekly'],
        ]);
        $this->assertSame('2026-12-11 14:30', $schedule->nextRunAt($reference)?->format('Y-m-d H:i'));

        SystemSetting::updateOrCreate(['key' => 'database_backup_schedule'], [
            'value' => [...$base, 'frequency' => 'monthly'],
        ]);
        $this->assertSame('2027-01-01 14:30', $schedule->nextRunAt($reference)?->format('Y-m-d H:i'));
    }

    public function test_scheduler_registers_the_selected_cron_frequency_and_heartbeat(): void
    {
        $scheduleService = app(DatabaseBackupSchedule::class);
        $settings = [
            'enabled' => true,
            'time' => '02:00',
            'timezone' => 'Asia/Manila',
            'weekday' => 1,
            'month_day' => 1,
            'retention_days' => 0,
        ];

        foreach ([
            ['frequency' => 'daily', 'expected' => '0 2 * * *'],
            ['frequency' => 'weekly', 'expected' => '0 2 * * 1'],
            ['frequency' => 'monthly', 'expected' => '0 2 1 * *'],
        ] as $case) {
            SystemSetting::updateOrCreate(['key' => 'database_backup_schedule'], [
                'value' => [...$settings, 'frequency' => $case['frequency']],
            ]);
            $scheduler = new Schedule('Asia/Manila');
            $scheduleService->register($scheduler);
            $backupEvents = array_values(array_filter(
                $scheduler->events(),
                fn ($event) => str_contains($event->getSummaryForDisplay(), 'hris:backup --source=scheduled')
            ));

            $this->assertCount(1, $backupEvents);
            $this->assertSame($case['expected'], $backupEvents[0]->getExpression());
            $this->assertCount(2, $scheduler->events());
        }

        SystemSetting::updateOrCreate(['key' => 'database_backup_schedule'], [
            'value' => [...$settings, 'enabled' => false, 'frequency' => 'daily'],
        ]);
        $disabledScheduler = new Schedule('Asia/Manila');
        $scheduleService->register($disabledScheduler);
        $this->assertCount(1, $disabledScheduler->events());
    }

    public function test_scheduler_health_requires_a_successful_backup_as_well_as_a_recent_heartbeat(): void
    {
        $schedule = app(DatabaseBackupSchedule::class);
        $settings = [
            'enabled' => true,
            'frequency' => 'daily',
            'time' => '02:00',
            'timezone' => 'Asia/Manila',
            'weekday' => 1,
            'month_day' => 1,
            'retention_days' => 0,
        ];
        $now = Carbon::parse('2026-12-10 10:00:00', 'Asia/Manila');

        $this->assertSame('scheduler_not_verified', $schedule->healthStatus($settings, [], $now));
        $this->assertSame('pending', $schedule->healthStatus($settings, [
            'heartbeat_at' => $now->copy()->subMinute()->toIso8601String(),
        ], $now));
        $this->assertSame('enabled', $schedule->healthStatus($settings, [
            'heartbeat_at' => $now->copy()->subMinute()->toIso8601String(),
            'last_result' => 'succeeded',
            'last_success_at' => $now->copy()->subHour()->toIso8601String(),
            'last_execution_at' => $now->copy()->subHour()->toIso8601String(),
            'last_backup_id' => 'verified-backup-id',
        ], $now));
        $this->assertSame('failed', $schedule->healthStatus($settings, [
            'heartbeat_at' => $now->copy()->subMinute()->toIso8601String(),
            'last_result' => 'failed',
            'last_success_at' => $now->copy()->subDay()->toIso8601String(),
            'last_failure_at' => $now->copy()->subHour()->toIso8601String(),
        ], $now));
        $settings['enabled'] = false;
        $this->assertSame('disabled', $schedule->healthStatus($settings, [], $now));
    }

    public function test_scheduler_heartbeat_and_execution_outcomes_are_persisted_privately(): void
    {
        $service = app(DatabaseBackupService::class);
        Log::spy();
        $service->recordSchedulerHeartbeat();
        $service->recordScheduledExecutionStart();
        $service->recordScheduledExecutionSuccess(['id' => 'backup-123']);
        $service->recordScheduledExecutionFailure(new RuntimeException('Client unavailable.'));

        $state = $service->schedulerState();
        $this->assertNotEmpty($state['heartbeat_at']);
        $this->assertSame('failed', $state['last_result']);
        $this->assertSame('backup-123', $state['last_backup_id']);
        $this->assertSame('Client unavailable.', $state['last_failure_reason']);
        $this->assertFileExists($this->backupDirectory.DIRECTORY_SEPARATOR.'.scheduler-state');
        Log::shouldNotHaveReceived('error');
    }

    public function test_mysql_client_settings_use_laravels_resolved_connection_configuration(): void
    {
        $originalDefault = config('database.default');
        $originalMysql = config('database.connections.mysql');
        config([
            'database.default' => 'mysql',
            'database.connections.mysql' => [
                'driver' => 'mysql',
                'url' => 'mysql://backup-probe:non-secret-test-value@127.0.0.1:3312/backup_probe?charset=utf8mb4',
                'host' => 'localhost',
                'port' => '3306',
                'database' => 'ignored_database',
                'username' => 'ignored_user',
                'password' => '',
                'unix_socket' => '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => null,
                'options' => [],
            ],
        ]);
        DB::purge('mysql');

        try {
            $method = new \ReflectionMethod(DatabaseBackupService::class, 'mysqlConnection');
            [$connection, $database] = $method->invoke(app(DatabaseBackupService::class));

            $this->assertSame('127.0.0.1', $connection['host']);
            $this->assertSame(3312, (int) $connection['port']);
            $this->assertSame('backup_probe', $database);
        } finally {
            config([
                'database.default' => $originalDefault,
                'database.connections.mysql' => $originalMysql,
            ]);
            DB::purge('mysql');
        }
    }

    public function test_windows_database_client_process_receives_required_environment_variables(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Windows process environment behavior is only applicable on Windows.');
        }

        $method = new \ReflectionMethod(DatabaseBackupService::class, 'clientProcessEnvironment');
        $environment = $method->invoke(app(DatabaseBackupService::class));

        $this->assertIsArray($environment);
        $this->assertArrayHasKey('SystemRoot', $environment);
        $this->assertArrayHasKey('PATH', $environment);

        $expectedHashes = [];
        foreach ($environment as $key => $value) {
            $expectedHashes[strtoupper($key)] = hash('sha256', $value);
        }
        $childCode = '$keys = '.var_export(array_keys($environment), true).'; $result = []; foreach ($keys as $key) { $result[strtoupper($key)] = hash("sha256", (string) getenv($key)); } echo json_encode($result);';
        $process = new Process([PHP_BINARY, '-r', $childCode], null, $environment);
        $process->mustRun();

        $this->assertSame($expectedHashes, json_decode($process->getOutput(), true));
    }

    public function test_backup_verification_decrypts_and_hashes_an_isolated_encrypted_fixture(): void
    {
        $originalDefault = config('database.default');
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => 'backup_test_database',
        ]);
        $auditLogger = Mockery::mock(AuditLogger::class);
        $auditLogger->shouldReceive('record')->once()->with('database_backup.verified', null, Mockery::type('array'));
        $this->app->instance(AuditLogger::class, $auditLogger);

        $id = (string) Str::uuid();
        $sql = "CREATE TABLE backup_probe (id INT);\n";
        $gzip = gzencode($sql, 6);
        $ciphertext = Crypt::encryptString(pack('N', 0).$gzip);
        $encryptedFile = 'CHRISBK1'.pack('N', strlen($ciphertext)).$ciphertext.pack('N', 0);
        $this->writeManifest($id, $encryptedFile, [
            'created_at' => '2026-12-10T08:00:00+08:00',
            'source' => 'manual',
            'database' => 'backup_test_database',
            'plaintext_size_bytes' => strlen($sql),
            'plaintext_sha256' => hash('sha256', $sql),
        ]);

        try {
            $manifest = app(DatabaseBackupService::class)->verify($id);
            config(['database.default' => $originalDefault]);

            $this->assertNotEmpty($manifest['verified_at']);
            $this->assertTrue(app(DatabaseBackupService::class)->history()[0]['verification_current']);
        } finally {
            config(['database.default' => $originalDefault]);
        }
    }

    public function test_restore_requires_a_recent_verification(): void
    {
        $id = (string) Str::uuid();
        $this->writeManifest($id, 'encrypted-payload', [
            'created_at' => '2026-12-10T08:00:00+08:00',
            'source' => 'manual',
            'database' => 'backup_test_database',
        ]);
        $actor = $this->makeAdmin();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Verify the backup again before restoring it.');
        app(DatabaseBackupService::class)->restore($id, $actor);
    }

    public function test_retention_removes_only_expired_verified_regular_backups(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'Asia/Manila'));
        $oldVerified = (string) Str::uuid();
        $latestVerified = (string) Str::uuid();
        $oldSafety = (string) Str::uuid();
        $oldUnverified = (string) Str::uuid();
        $verifiedAt = '2026-11-01T10:00:00+08:00';

        $this->writeManifest($oldVerified, 'old-verified', [
            'created_at' => '2026-10-01T10:00:00+08:00',
            'source' => 'manual',
            'verified_at' => $verifiedAt,
        ]);
        $this->writeManifest($latestVerified, 'latest-verified', [
            'created_at' => '2026-11-01T10:00:00+08:00',
            'source' => 'scheduled',
            'verified_at' => $verifiedAt,
        ]);
        $this->writeManifest($oldSafety, 'old-safety', [
            'created_at' => '2026-09-01T10:00:00+08:00',
            'source' => 'pre_restore',
            'verified_at' => $verifiedAt,
        ]);
        $this->writeManifest($oldUnverified, 'old-unverified', [
            'created_at' => '2026-09-01T10:00:00+08:00',
            'source' => 'manual',
        ]);
        $service = app(DatabaseBackupService::class);
        $actor = $this->makeAdmin();

        $this->assertCount(1, $service->retentionPreview(30));
        $this->assertSame([$oldVerified], $service->pruneExpired(30, $actor));
        $this->assertFileDoesNotExist($this->backupPath($oldVerified));
        $this->assertFileExists($this->backupPath($latestVerified));
        $this->assertFileExists($this->backupPath($oldSafety));
        $this->assertFileExists($this->backupPath($oldUnverified));
        $this->assertDatabaseHas('audit_logs', ['action' => 'database_backup.deleted']);
    }

    public function test_individual_delete_removes_only_selected_backup_and_audits_actor(): void
    {
        $oldVerified = (string) Str::uuid();
        $latestVerified = (string) Str::uuid();
        $unverified = (string) Str::uuid();
        $verifiedAt = '2026-11-01T10:00:00+08:00';

        $this->writeManifest($oldVerified, 'old-verified', [
            'created_at' => '2026-10-01T10:00:00+08:00',
            'source' => 'manual',
            'verified_at' => $verifiedAt,
        ]);
        $this->writeManifest($latestVerified, 'latest-verified', [
            'created_at' => '2026-11-01T10:00:00+08:00',
            'source' => 'scheduled',
            'verified_at' => $verifiedAt,
        ]);
        $this->writeManifest($unverified, 'unverified', [
            'created_at' => '2026-09-01T10:00:00+08:00',
            'source' => 'manual',
        ]);
        $actor = $this->makeAdmin();

        $this->actingAs($actor);
        app(DatabaseBackupService::class)->delete($oldVerified, $actor);

        $this->assertFileDoesNotExist($this->backupPath($oldVerified));
        $this->assertFileDoesNotExist($this->backupDirectory.DIRECTORY_SEPARATOR.$oldVerified.'.json');
        $this->assertFileExists($this->backupPath($latestVerified));
        $this->assertFileExists($this->backupDirectory.DIRECTORY_SEPARATOR.$latestVerified.'.json');
        $this->assertFileExists($this->backupPath($unverified));
        $this->assertFileExists($this->backupDirectory.DIRECTORY_SEPARATOR.$unverified.'.json');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'database_backup.deleted',
            'user_id' => $actor->id,
        ]);
        $audit = DB::table('audit_logs')->where('action', 'database_backup.deleted')->first();
        $metadata = json_decode($audit->metadata, true);
        $this->assertSame($oldVerified, $metadata['backup_id']);
        $this->assertSame('individual', $metadata['deletion_type']);
        $this->assertTrue($metadata['backup_file_removed']);
        $this->assertTrue($metadata['metadata_removed']);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'database_backup.deletion_started',
            'user_id' => $actor->id,
        ]);
    }

    public function test_backup_deletion_audit_records_completion_only_after_files_are_removed(): void
    {
        $olderVerified = (string) Str::uuid();
        $latestVerified = (string) Str::uuid();
        $this->writeManifest($olderVerified, 'older-verified', [
            'created_at' => '2026-10-01T10:00:00+08:00',
            'verified_at' => '2026-10-01T10:05:00+08:00',
        ]);
        $this->writeManifest($latestVerified, 'latest-verified', [
            'created_at' => '2026-11-01T10:00:00+08:00',
            'verified_at' => '2026-11-01T10:05:00+08:00',
        ]);
        $backupPath = $this->backupPath($olderVerified);
        $manifestPath = $this->backupDirectory.DIRECTORY_SEPARATOR.$olderVerified.'.json';
        $actions = [];
        $logger = Mockery::mock(AuditLogger::class);
        $logger->shouldReceive('record')->twice()->withArgs(
            function ($action, $subject, $metadata) use (&$actions, $backupPath, $manifestPath): bool {
                $actions[] = $action;
                if ($action === 'database_backup.deletion_started') {
                    $this->assertFileExists($backupPath);
                    $this->assertFileExists($manifestPath);
                }
                if ($action === 'database_backup.deleted') {
                    $this->assertFileDoesNotExist($backupPath);
                    $this->assertFileDoesNotExist($manifestPath);
                    $this->assertTrue($metadata['backup_file_removed']);
                    $this->assertTrue($metadata['metadata_removed']);
                }

                return true;
            }
        );
        $actor = $this->makeAdmin();
        $this->actingAs($actor);
        $service = new DatabaseBackupService($logger, app(BackupFileArchiveService::class));

        $service->delete($olderVerified, $actor);

        $this->assertSame(['database_backup.deletion_started', 'database_backup.deleted'], $actions);
    }

    public function test_partial_backup_deletion_is_audited_as_failed(): void
    {
        $id = (string) Str::uuid();
        $this->writeManifest($id, 'partial-delete', ['source' => 'manual']);
        $backupPath = $this->backupPath($id);
        $manifestPath = $this->backupDirectory.DIRECTORY_SEPARATOR.$id.'.json';
        $actions = [];
        $logger = Mockery::mock(AuditLogger::class);
        $logger->shouldReceive('record')->twice()->withArgs(
            function ($action, $subject, $metadata) use (&$actions, $manifestPath, $backupPath): bool {
                $actions[] = $action;
                if ($action === 'database_backup.deletion_started') {
                    $this->assertFileExists($backupPath);
                    $this->assertFileExists($manifestPath);
                    $this->assertTrue(unlink($manifestPath));
                    $this->assertTrue(mkdir($manifestPath));
                }
                if ($action === 'database_backup.deletion_failed') {
                    $this->assertFileDoesNotExist($backupPath);
                    $this->assertDirectoryExists($manifestPath);
                    $this->assertTrue($metadata['backup_file_removed']);
                    $this->assertFalse($metadata['metadata_removed']);
                }

                return true;
            }
        );
        $actor = $this->makeAdmin();
        $this->actingAs($actor);
        $service = new DatabaseBackupService($logger, app(BackupFileArchiveService::class));

        try {
            $service->delete($id, $actor);
            $this->fail('A partial deletion must not be reported as completed.');
        } catch (RuntimeException) {
            $this->assertSame(['database_backup.deletion_started', 'database_backup.deletion_failed'], $actions);
        } finally {
            if (is_dir($manifestPath)) {
                rmdir($manifestPath);
            }
        }
    }

    public function test_individual_delete_protects_safety_and_latest_verified_backups(): void
    {
        $latestVerified = (string) Str::uuid();
        $safetyBackup = (string) Str::uuid();
        $this->writeManifest($latestVerified, 'latest', [
            'created_at' => '2026-11-01T10:00:00+08:00',
            'source' => 'manual',
            'verified_at' => '2026-11-01T10:00:00+08:00',
        ]);
        $this->writeManifest($safetyBackup, 'safety', [
            'created_at' => '2026-10-01T10:00:00+08:00',
            'source' => 'pre_restore',
            'verified_at' => '2026-10-01T10:00:00+08:00',
        ]);
        $service = app(DatabaseBackupService::class);
        $actor = $this->makeAdmin();

        try {
            $service->delete($safetyBackup, $actor);
            $this->fail('Pre-restore safety backups must be protected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Pre-restore safety backups are protected and cannot be deleted here.', $exception->getMessage());
        }

        try {
            $service->delete($latestVerified, $actor);
            $this->fail('The newest verified backup must be protected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The newest verified backup is protected from deletion.', $exception->getMessage());
        }

        $this->assertFileExists($this->backupPath($latestVerified));
        $this->assertFileExists($this->backupPath($safetyBackup));
    }

    public function test_individual_delete_rejects_invalid_identifiers_and_active_restore_lock(): void
    {
        $candidate = (string) Str::uuid();
        $this->writeManifest($candidate, 'candidate', [
            'source' => 'manual',
        ]);
        $service = app(DatabaseBackupService::class);
        $actor = $this->makeAdmin();

        try {
            $service->delete('../outside', $actor);
            $this->fail('Path traversal identifiers must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The backup identifier is invalid.', $exception->getMessage());
        }

        $lockPath = $this->backupDirectory.DIRECTORY_SEPARATOR.'.operation.lock';
        $lock = fopen($lockPath, 'c');
        $this->assertIsResource($lock);
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $service->delete($candidate, $actor);
            $this->fail('Deletion must not run while another backup operation holds the lock.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Another backup or restore operation is already in progress.', $exception->getMessage());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $this->assertFileExists($this->backupPath($candidate));
    }

    public function test_individual_delete_cleans_metadata_when_the_backup_file_is_missing(): void
    {
        $id = (string) Str::uuid();
        $this->writeManifest($id, 'missing-backup', [
            'source' => 'manual',
        ]);
        unlink($this->backupPath($id));

        app(DatabaseBackupService::class)->delete($id, $this->makeAdmin());

        $this->assertFileDoesNotExist($this->backupDirectory.DIRECTORY_SEPARATOR.$id.'.json');
    }

    private function writeManifest(string $id, string $encryptedFile, array $overrides = []): void
    {
        if (! is_dir($this->backupDirectory)) {
            mkdir($this->backupDirectory, 0700, true);
        }

        file_put_contents($this->backupPath($id), $encryptedFile);
        $manifest = array_merge([
            'id' => $id,
            'version' => 1,
            'source' => 'manual',
            'created_at' => '2026-12-10T08:00:00+08:00',
            'created_by' => null,
            'database' => 'backup_test_database',
            'filename' => $id.'.hrisbak',
            'size_bytes' => strlen($encryptedFile),
            'plaintext_size_bytes' => 18,
            'ciphertext_sha256' => hash('sha256', $encryptedFile),
            'plaintext_sha256' => hash('sha256', 'CREATE TABLE probe;'),
        ], $overrides);

        file_put_contents(
            $this->backupDirectory.DIRECTORY_SEPARATOR.$id.'.json',
            Crypt::encryptString(json_encode($manifest, JSON_THROW_ON_ERROR))
        );
    }

    private function backupPath(string $id): string
    {
        return $this->backupDirectory.DIRECTORY_SEPARATOR.$id.'.hrisbak';
    }

    private function makeAdmin(): User
    {
        return User::create([
            'name' => 'Backup Test Administrator',
            'email' => 'backup-admin-'.Str::lower(Str::random(8)).'@example.test',
            'password' => 'TestAccount123!',
            'role' => 'admin',
            'is_active' => true,
        ]);
    }
}
