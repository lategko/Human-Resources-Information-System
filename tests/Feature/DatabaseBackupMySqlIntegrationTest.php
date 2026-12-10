<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DatabaseBackupService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class DatabaseBackupMySqlIntegrationTest extends TestCase
{
    public function test_mysql_backup_restores_data_in_a_new_isolated_database(): void
    {
        if (getenv('HRIS_RUN_MYSQL_BACKUP_INTEGRATION_TESTS') !== '1') {
            $this->markTestSkipped('Set HRIS_RUN_MYSQL_BACKUP_INTEGRATION_TESTS=1 to run the isolated MySQL restore test.');
        }

        $originalDefault = config('database.default');
        $originalConnection = config('database.connections.mysql');
        $adminConnection = [...$originalConnection, 'database' => 'mysql'];
        $targetDatabase = 'hris_backup_test_'.Str::lower(Str::random(12));
        $created = false;
        $backupDirectory = storage_path('app/private/'.config('hris_backup.directory', 'hris-backups'));
        $createdBackupIds = [];
        $schedulerStatePath = $backupDirectory.DIRECTORY_SEPARATOR.'.scheduler-state';
        $previousSchedulerState = is_file($schedulerStatePath)
            ? file_get_contents($schedulerStatePath)
            : false;

        try {
            config(['database.connections.backup_admin' => $adminConnection]);
            $exists = DB::connection('backup_admin')->selectOne(
                'SELECT SCHEMA_NAME FROM information_schema.schemata WHERE SCHEMA_NAME = ?',
                [$targetDatabase]
            );
            $this->assertNull($exists, 'The isolated database name must not already exist.');
            $this->assertNotSame('mysql', $targetDatabase);

            DB::connection('backup_admin')->statement(
                "CREATE DATABASE `{$targetDatabase}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            );
            $created = true;

            config(['database.connections.mysql.database' => $targetDatabase]);
            config(['database.default' => 'mysql']);
            DB::purge('mysql');

            Schema::connection('mysql')->create('backup_probe', function ($table) {
                $table->id();
                $table->string('state');
            });
            Schema::connection('mysql')->create('audit_logs', function ($table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('action');
                $table->string('subject_type')->nullable();
                $table->unsignedBigInteger('subject_id')->nullable();
                $table->json('metadata')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamps();
            });
            DB::connection('mysql')->table('backup_probe')->insert(['state' => 'before restore']);

            $actor = new User;
            $actor->forceFill(['id' => 1]);
            $backupService = app(DatabaseBackupService::class);
            $backup = $backupService->create('manual');
            $createdBackupIds[] = $backup['id'];
            $backupPath = $backupDirectory.DIRECTORY_SEPARATOR.$backup['id'].'.hrisbak';
            $encryptedFile = file_get_contents($backupPath);
            $this->assertIsString($encryptedFile);
            $this->assertStringStartsWith('CHRISBK1', $encryptedFile);
            $this->assertStringNotContainsString('CREATE TABLE `backup_probe`', $encryptedFile);
            $this->assertGreaterThan(0, $backup['size_bytes']);
            $this->assertNotEmpty($backup['verified_at']);
            $backupService->verify($backup['id']);

            $this->assertSame(0, Artisan::call('hris:backup', ['--source' => 'scheduled']));
            $scheduledState = $backupService->schedulerState();
            $this->assertSame('succeeded', $scheduledState['last_result']);
            $this->assertSame($targetDatabase, $backupService->history()[0]['database']);
            $createdBackupIds[] = $scheduledState['last_backup_id'];

            DB::connection('mysql')->table('backup_probe')->update(['state' => 'after mutation']);

            $originalBackupFile = file_get_contents($backupPath);
            $this->assertIsString($originalBackupFile);
            file_put_contents($backupPath, substr_replace(
                $originalBackupFile,
                chr(ord($originalBackupFile[10]) ^ 1),
                10,
                1
            ));
            try {
                $backupService->restore($backup['id'], $actor);
                $this->fail('A modified backup file must be rejected before restoration.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('The backup file failed its integrity check.', $exception->getMessage());
            } finally {
                file_put_contents($backupPath, $originalBackupFile);
            }
            $this->assertSame('after mutation', DB::connection('mysql')->table('backup_probe')->value('state'));

            $invalidSql = 'THIS IS NOT VALID SQL;'.PHP_EOL;
            $compressedSql = gzencode($invalidSql, 6);
            $encryptedChunk = Crypt::encryptString(pack('N', 0).$compressedSql);
            $invalidBackupBytes = 'CHRISBK1'.pack('N', strlen($encryptedChunk)).$encryptedChunk.pack('N', 0);
            $invalidBackupId = (string) Str::uuid();
            $createdBackupIds[] = $invalidBackupId;
            $invalidManifest = [
                'id' => $invalidBackupId,
                'version' => 1,
                'source' => 'manual',
                'created_at' => now('Asia/Manila')->toIso8601String(),
                'created_by' => null,
                'database' => $targetDatabase,
                'filename' => $invalidBackupId.'.hrisbak',
                'size_bytes' => strlen($invalidBackupBytes),
                'plaintext_size_bytes' => strlen($invalidSql),
                'ciphertext_sha256' => hash('sha256', $invalidBackupBytes),
                'plaintext_sha256' => hash('sha256', $invalidSql),
            ];
            file_put_contents(
                $backupDirectory.DIRECTORY_SEPARATOR.$invalidBackupId.'.hrisbak',
                $invalidBackupBytes
            );
            file_put_contents(
                $backupDirectory.DIRECTORY_SEPARATOR.$invalidBackupId.'.json',
                Crypt::encryptString(json_encode($invalidManifest, JSON_THROW_ON_ERROR))
            );
            $backupService->verify($invalidBackupId);
            $knownBackupIds = array_column($backupService->history(), 'id');
            try {
                $backupService->restore($invalidBackupId, $actor);
                $this->fail('A syntactically invalid SQL backup must trigger automatic rollback.');
            } catch (\RuntimeException $exception) {
                $this->assertSame(
                    'Restore failed. The database was recovered from a new safety backup.',
                    $exception->getMessage()
                );
            }
            $rollbackSafetyIds = array_values(array_diff(
                array_column($backupService->history(), 'id'),
                $knownBackupIds
            ));
            $this->assertCount(1, $rollbackSafetyIds);
            $createdBackupIds[] = $rollbackSafetyIds[0];
            $this->assertSame('after mutation', DB::connection('mysql')->table('backup_probe')->value('state'));
            $this->assertSame(
                1,
                DB::connection('mysql')->table('audit_logs')
                    ->where('action', 'database_backup.restore_failed_rolled_back')
                    ->count()
            );

            $restoration = $backupService->restore($backup['id'], $actor);
            $createdBackupIds[] = $restoration['safety_backup']['id'];

            $this->assertSame(
                'before restore',
                DB::connection('mysql')->table('backup_probe')->value('state')
            );
            $this->assertNotSame($backup['id'], $restoration['safety_backup']['id']);
            $this->assertSame(
                1,
                DB::connection('mysql')->table('audit_logs')->where('action', 'database_backup.restored')->count()
            );
        } finally {
            DB::purge('mysql');
            config(['database.connections.mysql' => $originalConnection]);
            config(['database.default' => $originalDefault]);
            DB::purge('backup_admin');
            if ($created) {
                DB::connection('backup_admin')->statement("DROP DATABASE `{$targetDatabase}`");
            }

            foreach (array_unique($createdBackupIds) as $id) {
                foreach ([
                    $backupDirectory.DIRECTORY_SEPARATOR.$id.'.json',
                    $backupDirectory.DIRECTORY_SEPARATOR.$id.'.hrisbak',
                ] as $path) {
                    if (is_file($path) && ! unlink($path)) {
                        throw new \RuntimeException('The isolated database backup test could not remove its own temporary artifact.');
                    }
                }
            }

            if ($previousSchedulerState === false) {
                if (is_file($schedulerStatePath) && ! unlink($schedulerStatePath)) {
                    throw new \RuntimeException('The isolated database backup test could not restore scheduler state.');
                }
            } elseif (file_put_contents($schedulerStatePath, $previousSchedulerState, LOCK_EX) === false) {
                throw new \RuntimeException('The isolated database backup test could not restore scheduler state.');
            }
        }
    }
}
