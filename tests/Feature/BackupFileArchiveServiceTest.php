<?php

namespace Tests\Feature;

use App\Services\BackupFileArchiveService;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class BackupFileArchiveServiceTest extends TestCase
{
    public function test_private_uploads_and_profile_photos_are_verified_and_staged(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $local = Storage::disk('local');
        $public = Storage::disk('public');
        $local->put('employee-imports/source.xlsx', 'workbook contents');
        $local->put('leave-documents/17/proof.pdf', 'private supporting document');
        $local->put('attendance-exceptions/17/evidence.pdf', 'attendance evidence');
        $local->put('hris-backups/old.hrisbak', 'must not be included');
        $public->put('profile-photos/17/avatar.webp', 'profile photo');
        $public->put('unmanaged/public-file.txt', 'outside the upload allowlist');

        $backupDirectory = $local->path('hris-backups');
        $this->assertDirectoryExists($backupDirectory);
        $databaseGzip = tempnam(sys_get_temp_dir(), 'hris-archive-db-');
        $databaseGzipCopy = tempnam(sys_get_temp_dir(), 'hris-archive-db-copy-');
        $bundle = $backupDirectory.DIRECTORY_SEPARATOR.'complete-bundle.zip';
        $stage = $local->path('restore-stage');
        mkdir($stage, 0700, true);
        file_put_contents($databaseGzip, gzencode('CREATE TABLE backup_probe (id INT);', 6));

        try {
            $archive = app(BackupFileArchiveService::class);
            $summary = $archive->createBundle($databaseGzip, $bundle, $backupDirectory);

            $this->assertSame(4, $summary['file_count']);
            $this->assertGreaterThan(0, $summary['file_size_bytes']);
            $this->assertNotEmpty($summary['bundle_sha256']);

            $verified = $archive->inspectBundle($bundle, $databaseGzipCopy, $stage, $backupDirectory);
            $this->assertSame($summary['file_count'], $verified['file_count']);
            $this->assertSame($summary['file_size_bytes'], $verified['file_size_bytes']);
            $this->assertSame($summary['file_manifest_sha256'], $verified['file_manifest_sha256']);
            $this->assertSame(file_get_contents($databaseGzip), file_get_contents($databaseGzipCopy));
            $this->assertSame(
                'private supporting document',
                file_get_contents($stage.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'leave-documents'.DIRECTORY_SEPARATOR.'17'.DIRECTORY_SEPARATOR.'proof.pdf')
            );
            $this->assertFileDoesNotExist($stage.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'hris-backups'.DIRECTORY_SEPARATOR.'old.hrisbak');
            $this->assertFileDoesNotExist($stage.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR.'unmanaged'.DIRECTORY_SEPARATOR.'public-file.txt');

            $local->delete('leave-documents/17/proof.pdf');
            $public->put('profile-photos/17/avatar.webp', 'profile photo changed after backup');
            $changes = [];
            $this->assertSame(4, $archive->restoreStagedFiles($stage, $backupDirectory, $changes));
            $this->assertSame('private supporting document', $local->get('leave-documents/17/proof.pdf'));
            $this->assertSame('profile photo', $public->get('profile-photos/17/avatar.webp'));

            $archive->rollbackRestoredFiles($changes);
            $this->assertFalse($local->exists('leave-documents/17/proof.pdf'));
            $this->assertSame('profile photo changed after backup', $public->get('profile-photos/17/avatar.webp'));
        } finally {
            foreach ([$databaseGzip, $databaseGzipCopy, $bundle] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            foreach (['employee-imports', 'leave-documents', 'attendance-exceptions', 'hris-backups', 'restore-stage'] as $directory) {
                $local->deleteDirectory($directory);
            }
            $public->deleteDirectory('profile-photos');
            $public->deleteDirectory('unmanaged');
        }
    }

    public function test_archive_rejects_path_traversal_in_uploaded_file_manifest(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $backupDirectory = Storage::disk('local')->path('hris-backups');
        mkdir($backupDirectory, 0700, true);
        $bundle = $backupDirectory.DIRECTORY_SEPARATOR.'unsafe-bundle.zip';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($bundle, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('database.sql.gz', gzencode('CREATE TABLE backup_probe (id INT);', 6));
        $zip->addFromString('files/private/../outside.txt', 'unsafe');
        $zip->addFromString('files-manifest.json', json_encode([
            'version' => 1,
            'files' => [[
                'disk' => 'private',
                'path' => '../outside.txt',
                'size_bytes' => 6,
                'sha256' => hash('sha256', 'unsafe'),
            ]],
        ], JSON_THROW_ON_ERROR));
        $zip->close();

        try {
            app(BackupFileArchiveService::class)->inspectBundle($bundle, null, null, $backupDirectory);
            $this->fail('A path traversal entry must not be accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The complete backup contains an unsafe uploaded-file path.', $exception->getMessage());
        } finally {
            if (is_file($bundle)) {
                unlink($bundle);
            }
            Storage::disk('local')->deleteDirectory('hris-backups');
        }
    }
}
