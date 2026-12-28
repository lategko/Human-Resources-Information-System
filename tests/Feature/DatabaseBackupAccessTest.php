<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DatabaseBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use Tests\TestCase;

class DatabaseBackupAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_backup_history_and_start_a_manual_backup(): void
    {
        $admin = $this->makeUser('admin', 'backup-admin');
        $backupService = Mockery::mock(DatabaseBackupService::class);
        $backupService->shouldReceive('history')->once()->andReturn([
            [
                'id' => 'e7f2341a-ae19-4b6a-84c0-71f4a8f57120',
                'created_at' => '2026-11-22T13:00:00+08:00',
                'source' => 'manual',
                'size_bytes' => 1024,
                'verified_at' => '2026-11-22T13:05:00+08:00',
                'verification_current' => true,
                'deletable' => false,
                'deletion_protection' => 'Newest verified backup protected',
            ],
            [
                'id' => 'c294b84d-c29c-4c9d-9e83-36463eff1c98',
                'created_at' => '2026-11-21T13:00:00+08:00',
                'source' => 'scheduled',
                'size_bytes' => 2048,
                'verified_at' => '2026-11-21T13:05:00+08:00',
                'verification_current' => true,
                'deletable' => true,
                'deletion_protection' => null,
            ],
        ]);
        $backupService->shouldReceive('schedulerState')->once()->andReturn([]);
        $backupService->shouldReceive('retentionPreview')->once()->with(0)->andReturn([]);
        $backupService->shouldReceive('create')
            ->once()
            ->with('manual', Mockery::on(fn (User $actor) => $actor->is($admin)))
            ->andReturn([
                'id' => 'e7f2341a-ae19-4b6a-84c0-71f4a8f57120',
                'created_at' => '2026-11-22T13:00:00+08:00',
                'size_bytes' => 1024,
            ]);
        $this->app->instance(DatabaseBackupService::class, $backupService);

        $response = $this->actingAs($admin)
            ->get(route('settings.system'))
            ->assertOk()
            ->assertSee('Backup Management Center')
            ->assertSee('CREATE BACKUP NOW')
            ->assertSee('Download encrypted backup')
            ->assertSee('Restore database backup')
            ->assertSee('Delete Backup')
            ->assertSee('Scheduler not verified');
        $this->assertSame(1, substr_count($response->getContent(), 'data-backup-restore-form'));
        $this->assertSame(2, substr_count($response->getContent(), 'data-restore-url='));
        $this->assertSame(1, substr_count($response->getContent(), 'Permanently delete the'));
        $this->assertStringContainsString('data-confirm-password="true"', $response->getContent());

        $this->actingAs($admin)
            ->post(route('settings.system.backups.store'))
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    public function test_admin_can_download_an_encrypted_backup_through_the_authorized_route(): void
    {
        $admin = $this->makeUser('admin', 'backup-download-admin');
        $backupId = 'e7f2341a-ae19-4b6a-84c0-71f4a8f57120';
        $path = tempnam(sys_get_temp_dir(), 'hris-backup-download-');
        file_put_contents($path, 'encrypted-test-payload');
        $backupService = Mockery::mock(DatabaseBackupService::class);
        $backupService->shouldReceive('download')->once()->with($backupId)->andReturn([
            'path' => $path,
            'filename' => 'camalaniugan-hris-20261122-130000.hrisbak',
        ]);
        $this->app->instance(DatabaseBackupService::class, $backupService);

        try {
            $this->actingAs($admin)
                ->get(route('settings.system.backups.download', $backupId))
                ->assertDownload('camalaniugan-hris-20261122-130000.hrisbak');
            $this->assertDatabaseHas('audit_logs', [
                'action' => 'database_backup.downloaded',
            ]);
        } finally {
            unlink($path);
        }
    }

    public function test_only_admin_can_access_backup_settings_and_actions(): void
    {
        $roles = [
            $this->makeUser('office_head', 'backup-head'),
            $this->makeUser('employee', 'backup-employee'),
            $this->makeUser('mayor', 'backup-mayor'),
        ];
        $backupId = 'e7f2341a-ae19-4b6a-84c0-71f4a8f57120';

        foreach ($roles as $user) {
            $this->actingAs($user)->get(route('settings.system'))->assertForbidden();
            $this->actingAs($user)->post(route('settings.system.backups.store'))->assertForbidden();
            $this->actingAs($user)->put(route('settings.system.backups.schedule'), [
                'enabled' => '1',
                'frequency' => 'daily',
                'time' => '02:00',
                'weekday' => 1,
                'month_day' => 1,
                'retention_days' => 0,
            ])->assertForbidden();
            $this->actingAs($user)->get(route('settings.system.backups.download', $backupId))->assertForbidden();
            $this->actingAs($user)->post(route('settings.system.backups.verify', $backupId))->assertForbidden();
            $this->actingAs($user)->post(route('settings.system.backups.restore', $backupId))->assertForbidden();
            $this->actingAs($user)->delete(route('settings.system.backups.delete', $backupId))->assertForbidden();
            $this->actingAs($user)->post(route('settings.system.backups.prune'))->assertForbidden();
        }
    }

    public function test_admin_can_delete_a_backup_through_the_authorized_route(): void
    {
        $admin = $this->makeUser('admin', 'backup-delete-admin');
        $backupId = 'e7f2341a-ae19-4b6a-84c0-71f4a8f57120';
        $backupService = Mockery::mock(DatabaseBackupService::class);
        $backupService->shouldReceive('delete')
            ->once()
            ->with($backupId, Mockery::on(fn (User $actor) => $actor->is($admin)));
        $this->app->instance(DatabaseBackupService::class, $backupService);

        $this->actingAs($admin)
            ->delete(route('settings.system.backups.delete', $backupId))
            ->assertSessionHasErrors('password');

        $this->actingAs($admin)
            ->delete(route('settings.system.backups.delete', $backupId), ['password' => 'wrong-password'])
            ->assertSessionHasErrors('password');

        $this->actingAs($admin)
            ->delete(route('settings.system.backups.delete', $backupId), ['password' => 'TestAccount123!'])
            ->assertRedirect()
            ->assertSessionHas('success', 'The selected backup and its metadata were deleted.');
    }

    public function test_admin_can_save_backup_schedule_and_optional_retention(): void
    {
        $admin = $this->makeUser('admin', 'backup-schedule-admin');

        $this->actingAs($admin)->put(route('settings.system.backups.schedule'), [
            'enabled' => '1',
            'frequency' => 'monthly',
            'time' => '03:15',
            'weekday' => 1,
            'month_day' => 15,
            'retention_days' => 90,
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame('monthly', \App\Models\SystemSetting::find('database_backup_schedule')->value['frequency']);
    }

    public function test_restore_requires_current_password_and_exact_confirmation(): void
    {
        $admin = $this->makeUser('admin', 'backup-restore-admin');
        $backupId = 'e7f2341a-ae19-4b6a-84c0-71f4a8f57120';
        $backupService = Mockery::mock(DatabaseBackupService::class);
        $backupService->shouldNotReceive('restore');
        $this->app->instance(DatabaseBackupService::class, $backupService);

        $this->actingAs($admin)->post(route('settings.system.backups.restore', $backupId), [
            'password' => 'wrong-password',
            'confirmation' => 'RESTORE',
        ])->assertSessionHasErrors('password');

        $this->actingAs($admin)->post(route('settings.system.backups.restore', $backupId), [
            'password' => 'TestAccount123!',
            'confirmation' => 'restore',
        ])->assertSessionHasErrors('confirmation');

        Artisan::shouldReceive('call')->twice()->andReturn(0);
        $backupService->shouldReceive('restore')
            ->once()
            ->with($backupId, Mockery::on(fn (User $actor) => $actor->is($admin)))
            ->andReturn([]);

        $this->actingAs($admin)->post(route('settings.system.backups.restore', $backupId), [
            'password' => 'TestAccount123!',
            'confirmation' => 'RESTORE',
        ])->assertRedirect()->assertSessionHas('success');
    }

    public function test_legacy_restore_warns_that_uploaded_files_are_not_included(): void
    {
        $admin = $this->makeUser('admin', 'backup-legacy-restore-admin');
        $backupId = 'e7f2341a-ae19-4b6a-84c0-71f4a8f57120';
        $backupService = Mockery::mock(DatabaseBackupService::class);
        $backupService->shouldReceive('restore')
            ->once()
            ->with($backupId, Mockery::on(fn (User $actor) => $actor->is($admin)))
            ->andReturn(['backup' => ['version' => 1]]);
        $this->app->instance(DatabaseBackupService::class, $backupService);
        Artisan::shouldReceive('call')->twice()->andReturn(0);

        $this->actingAs($admin)
            ->post(route('settings.system.backups.restore', $backupId), [
                'password' => 'TestAccount123!',
                'confirmation' => 'RESTORE',
            ])
            ->assertRedirect()
            ->assertSessionHas(
                'warning',
                'The database was restored from a legacy database-only backup. Uploaded files were not included and existing files were preserved.'
            );
    }

    private function makeUser(string $role, string $prefix): User
    {
        return User::create([
            'name' => ucfirst($prefix),
            'email' => $prefix.'@example.test',
            'password' => 'TestAccount123!',
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
