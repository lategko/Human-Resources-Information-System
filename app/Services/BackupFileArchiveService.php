<?php

namespace App\Services;

use FilesystemIterator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use ZipArchive;

class BackupFileArchiveService
{
    private const DATABASE_ENTRY = 'database.sql.gz';

    private const FILES_MANIFEST_ENTRY = 'files-manifest.json';

    private const FILES_MANIFEST_VERSION = 1;

    private const MAX_FILES_MANIFEST_BYTES = 67108864;

    public function createBundle(
        string $databaseGzipPath,
        string $bundlePath,
        string $backupDirectory
    ): array {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('The ZIP extension is required to create a complete HRIS backup.');
        }

        $files = $this->collectFiles($backupDirectory);
        $fileEntries = array_map(fn (array $file): array => [
            'disk' => $file['disk'],
            'path' => $file['relative_path'],
            'size_bytes' => $file['size_bytes'],
            'sha256' => $file['sha256'],
        ], $files);
        $manifestJson = json_encode([
            'version' => self::FILES_MANIFEST_VERSION,
            'files' => $fileEntries,
        ], JSON_THROW_ON_ERROR);
        $manifestPath = tempnam(dirname($bundlePath), 'file-manifest-');
        if ($manifestPath === false) {
            throw new RuntimeException('The private file manifest could not be created.');
        }

        $zip = new ZipArchive;
        $opened = false;
        $closed = false;

        try {
            if (file_put_contents($manifestPath, $manifestJson, LOCK_EX) !== strlen($manifestJson)) {
                throw new RuntimeException('The private file manifest could not be written completely.');
            }
            if (DIRECTORY_SEPARATOR !== '\\' && ! chmod($manifestPath, 0600)) {
                throw new RuntimeException('The private file manifest could not be protected.');
            }

            if ($zip->open($bundlePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('The complete backup archive could not be opened for writing.');
            }
            $opened = true;

            $this->addArchiveFile($zip, $databaseGzipPath, self::DATABASE_ENTRY);
            $this->addArchiveFile($zip, $manifestPath, self::FILES_MANIFEST_ENTRY);
            foreach ($files as $file) {
                $this->addArchiveFile($zip, $file['absolute_path'], $file['archive_path']);
            }

            if (! $zip->close()) {
                throw new RuntimeException('The complete backup archive could not be finalized.');
            }
            $closed = true;
        } finally {
            if ($opened && ! $closed) {
                $zip->close();
            }
            if (is_file($manifestPath) && ! unlink($manifestPath)) {
                throw new RuntimeException('The temporary private file manifest could not be removed.');
            }
        }

        $this->assertSameInventory($files, $this->collectFiles($backupDirectory));
        $summary = $this->inspectBundle($bundlePath, null, null, $backupDirectory);
        $databaseGzipHash = hash_file('sha256', $databaseGzipPath);
        if (! is_string($databaseGzipHash)
            || ! hash_equals($databaseGzipHash, $summary['database_gzip_sha256'])) {
            throw new RuntimeException('The database dump changed while the complete backup archive was being created.');
        }

        $bundleHash = hash_file('sha256', $bundlePath);
        $bundleSize = filesize($bundlePath);
        if (! is_string($bundleHash) || ! is_int($bundleSize) || $bundleSize < 1) {
            throw new RuntimeException('The complete backup archive could not be measured.');
        }

        return [
            ...$summary,
            'bundle_sha256' => $bundleHash,
            'bundle_size_bytes' => $bundleSize,
        ];
    }

    public function inspectBundle(
        string $bundlePath,
        ?string $databaseGzipDestination,
        ?string $filesStageRoot,
        string $backupDirectory
    ): array {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('The ZIP extension is required to verify this complete HRIS backup.');
        }

        $zip = new ZipArchive;
        if ($zip->open($bundlePath, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('The encrypted backup payload is not a readable complete-file archive.');
        }

        try {
            $entries = $this->indexArchiveEntries($zip);
            if (! isset($entries[self::DATABASE_ENTRY], $entries[self::FILES_MANIFEST_ENTRY])) {
                throw new RuntimeException('The complete backup archive is missing required database or file metadata.');
            }

            $manifestSize = $entries[self::FILES_MANIFEST_ENTRY]['size'] ?? null;
            if (! is_int($manifestSize) || $manifestSize < 2 || $manifestSize > self::MAX_FILES_MANIFEST_BYTES) {
                throw new RuntimeException('The complete backup file manifest has an invalid size.');
            }
            $manifestJson = $this->readArchiveEntry($zip, self::FILES_MANIFEST_ENTRY, self::MAX_FILES_MANIFEST_BYTES);
            $manifestHash = hash('sha256', $manifestJson);
            $fileEntries = json_decode($manifestJson, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($fileEntries)
                || ($fileEntries['version'] ?? null) !== self::FILES_MANIFEST_VERSION
                || ! is_array($fileEntries['files'] ?? null)) {
                throw new RuntimeException('The complete backup file manifest is malformed or unsupported.');
            }

            $privateRoot = Storage::disk('local')->path('');
            $backupRelativePath = $this->relativePathIfWithin($backupDirectory, $privateRoot);
            $expectedNames = [
                self::DATABASE_ENTRY => true,
                self::FILES_MANIFEST_ENTRY => true,
            ];
            $normalizedFiles = [];
            $totalBytes = 0;

            foreach ($fileEntries['files'] as $entry) {
                if (! is_array($entry)
                    || ! is_string($entry['disk'] ?? null)
                    || ! is_string($entry['path'] ?? null)
                    || ! is_int($entry['size_bytes'] ?? null)
                    || $entry['size_bytes'] < 0
                    || ! is_string($entry['sha256'] ?? null)
                    || preg_match('/\A[a-f0-9]{64}\z/', $entry['sha256']) !== 1) {
                    throw new RuntimeException('The complete backup contains an invalid uploaded-file entry.');
                }

                $this->assertSafeFilePath($entry['disk'], $entry['path'], $backupRelativePath);
                $archivePath = 'files/'.$entry['disk'].'/'.$entry['path'];
                if (isset($expectedNames[$archivePath])) {
                    throw new RuntimeException('The complete backup contains duplicate uploaded-file paths.');
                }
                $expectedNames[$archivePath] = true;
                $normalizedFiles[] = [
                    ...$entry,
                    'archive_path' => $archivePath,
                ];
                if ($entry['size_bytes'] > PHP_INT_MAX - $totalBytes) {
                    throw new RuntimeException('The complete backup file sizes exceed the supported range.');
                }
                $totalBytes += $entry['size_bytes'];
            }

            if (count($entries) !== count($expectedNames)
                || array_diff_key($entries, $expectedNames) !== []
                || array_diff_key($expectedNames, $entries) !== []) {
                throw new RuntimeException('The complete backup archive contains missing or unexpected entries.');
            }

            if ($filesStageRoot !== null) {
                $this->assertSafeDirectoryRoot($filesStageRoot, true);
            }

            $databaseInfo = $this->streamArchiveEntry(
                $zip,
                self::DATABASE_ENTRY,
                $databaseGzipDestination
            );
            $expectedDatabaseSize = $entries[self::DATABASE_ENTRY]['size'] ?? null;
            if (! is_int($expectedDatabaseSize) || $databaseInfo['size_bytes'] !== $expectedDatabaseSize) {
                throw new RuntimeException('The database component in the complete backup has an invalid size.');
            }

            foreach ($normalizedFiles as $entry) {
                $archiveInfo = $entries[$entry['archive_path']];
                if (($archiveInfo['size'] ?? null) !== $entry['size_bytes']) {
                    throw new RuntimeException('An uploaded file in the complete backup has an invalid size.');
                }

                $destination = $filesStageRoot === null
                    ? null
                    : $this->stagedFilePath($filesStageRoot, $entry['disk'], $entry['path']);
                $fileInfo = $this->streamArchiveEntry($zip, $entry['archive_path'], $destination);
                if ($fileInfo['size_bytes'] !== $entry['size_bytes']
                    || ! hash_equals($entry['sha256'], $fileInfo['sha256'])) {
                    throw new RuntimeException('An uploaded file in the complete backup failed its integrity check.');
                }
            }

            return [
                'file_count' => count($normalizedFiles),
                'file_size_bytes' => $totalBytes,
                'file_manifest_sha256' => $manifestHash,
                'database_gzip_size_bytes' => $databaseInfo['size_bytes'],
                'database_gzip_sha256' => $databaseInfo['sha256'],
            ];
        } finally {
            $zip->close();
        }
    }

    public function restoreStagedFiles(
        string $filesStageRoot,
        string $backupDirectory,
        array &$changes
    ): int {
        $restored = 0;

        foreach (['private', 'public'] as $disk) {
            $stageRoot = $filesStageRoot.DIRECTORY_SEPARATOR.$disk;
            if (! is_dir($stageRoot)) {
                continue;
            }
            $this->assertSafeDirectoryRoot($stageRoot, false);

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($stageRoot, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $item) {
                if ($item->isLink()) {
                    throw new RuntimeException('A staged backup file is a symbolic link and cannot be restored.');
                }
                if (! $item->isFile()) {
                    continue;
                }

                $stageRealPath = $item->getRealPath();
                if (! is_string($stageRealPath) || ! $this->isPathWithin($stageRealPath, $stageRoot)) {
                    throw new RuntimeException('A staged backup file is outside the protected restore directory.');
                }
                $relativePath = str_replace(
                    DIRECTORY_SEPARATOR,
                    '/',
                    substr($stageRealPath, strlen(realpath($stageRoot).DIRECTORY_SEPARATOR))
                );
                $privateRoot = Storage::disk('local')->path('');
                $backupRelativePath = $this->relativePathIfWithin($backupDirectory, $privateRoot);
                $this->assertSafeFilePath($disk, $relativePath, $backupRelativePath);
                $this->installFile($disk, $relativePath, $stageRealPath, $backupRelativePath, $changes);
                $restored++;
            }
        }

        return $restored;
    }

    public function rollbackRestoredFiles(array $changes): void
    {
        foreach (array_reverse($changes) as $change) {
            $destination = $change['destination'];
            if (is_link($destination)) {
                throw new RuntimeException('A restored file became a symbolic link during rollback.');
            }
            if (file_exists($destination) && ! unlink($destination)) {
                throw new RuntimeException('A partially restored file could not be removed during rollback.');
            }
            if (is_string($change['backup_path']) && ! rename($change['backup_path'], $destination)) {
                throw new RuntimeException('The original uploaded file could not be recovered during rollback.');
            }
        }
    }

    public function finalizeRestoredFiles(array $changes): void
    {
        foreach ($changes as $change) {
            $backupPath = $change['backup_path'];
            if (is_string($backupPath) && is_file($backupPath) && ! unlink($backupPath)) {
                Log::warning('A replaced file from a completed HRIS restore could not be removed.', [
                    'path_hash' => hash('sha256', $backupPath),
                ]);
            }
        }
    }

    private function collectFiles(string $backupDirectory): array
    {
        $files = [];
        $this->appendFiles(
            $files,
            'private',
            Storage::disk('local')->path(''),
            '',
            $backupDirectory
        );
        $this->appendFiles(
            $files,
            'public',
            Storage::disk('public')->path('profile-photos'),
            'profile-photos',
            null
        );
        usort($files, fn (array $left, array $right): int => strcmp($left['archive_path'], $right['archive_path']));

        return $files;
    }

    private function appendFiles(
        array &$files,
        string $disk,
        string $scanRoot,
        string $pathPrefix,
        ?string $excludedDirectory
    ): void {
        if (! file_exists($scanRoot)) {
            return;
        }
        if (is_link($scanRoot) || ! is_dir($scanRoot)) {
            throw new RuntimeException('An uploaded-file backup root is not a safe directory.');
        }

        $root = realpath($scanRoot);
        if (! is_string($root)) {
            throw new RuntimeException('An uploaded-file backup root could not be resolved.');
        }

        $directory = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        $filter = new RecursiveCallbackFilterIterator(
            $directory,
            function (SplFileInfo $current) use ($disk, $excludedDirectory): bool {
                $path = $current->getPathname();
                if ($disk === 'private'
                    && is_string($excludedDirectory)
                    && $this->isPathWithin($path, $excludedDirectory)) {
                    return false;
                }
                if ($current->isLink()) {
                    throw new RuntimeException('A symbolic link exists in uploaded-file storage; the backup was stopped.');
                }

                return true;
            }
        );

        foreach (new RecursiveIteratorIterator($filter) as $item) {
            if ($item->isDir()) {
                continue;
            }
            if ($item->isLink() || ! $item->isFile()) {
                throw new RuntimeException('Uploaded-file storage contains an unsupported filesystem entry.');
            }

            $path = $item->getRealPath();
            if (! is_string($path) || ! $this->isPathWithin($path, $root)) {
                throw new RuntimeException('An uploaded file is outside its configured storage root.');
            }
            $relativePath = str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($root.DIRECTORY_SEPARATOR)));
            if ($pathPrefix !== '') {
                $relativePath = $pathPrefix.'/'.$relativePath;
            }

            $this->assertSafeFilePath($disk, $relativePath, null);
            $size = filesize($path);
            $hash = hash_file('sha256', $path);
            if (! is_int($size) || ! is_string($hash)) {
                throw new RuntimeException('An uploaded file could not be measured for backup.');
            }
            $files[] = [
                'disk' => $disk,
                'relative_path' => $relativePath,
                'archive_path' => 'files/'.$disk.'/'.$relativePath,
                'absolute_path' => $path,
                'size_bytes' => $size,
                'sha256' => $hash,
            ];
        }
    }

    private function assertSameInventory(array $original, array $current): void
    {
        if (count($original) !== count($current)) {
            throw new RuntimeException('Uploaded files changed while the complete backup was being created; retry the backup.');
        }

        foreach ($original as $index => $file) {
            $currentFile = $current[$index] ?? null;
            if (! is_array($currentFile)
                || $currentFile['archive_path'] !== $file['archive_path']
                || $currentFile['size_bytes'] !== $file['size_bytes']
                || ! hash_equals($file['sha256'], $currentFile['sha256'])) {
                throw new RuntimeException('Uploaded files changed while the complete backup was being created; retry the backup.');
            }
        }
    }

    private function addArchiveFile(ZipArchive $zip, string $source, string $entryName): void
    {
        if (! $zip->addFile($source, $entryName)) {
            throw new RuntimeException('A database or uploaded file could not be added to the complete backup.');
        }
        if (! $zip->setCompressionName($entryName, ZipArchive::CM_STORE)) {
            throw new RuntimeException('A database or uploaded file could not be prepared for the complete backup.');
        }
    }

    private function indexArchiveEntries(ZipArchive $zip): array
    {
        $entries = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            if (! is_array($stat)
                || ! is_string($stat['name'] ?? null)
                || ! is_int($stat['size'] ?? null)
                || str_ends_with($stat['name'], '/')) {
                throw new RuntimeException('The complete backup archive contains an invalid entry.');
            }
            if (isset($entries[$stat['name']])) {
                throw new RuntimeException('The complete backup archive contains duplicate entry names.');
            }

            $attributes = 0;
            $system = 0;
            if ($zip->getExternalAttributesIndex($index, $system, $attributes)
                && $system === ZipArchive::OPSYS_UNIX) {
                $type = ($attributes >> 16) & 0170000;
                if ($type !== 0 && $type !== 0100000) {
                    throw new RuntimeException('The complete backup archive contains a non-regular filesystem entry.');
                }
            }

            $entries[$stat['name']] = $stat;
        }

        return $entries;
    }

    private function readArchiveEntry(ZipArchive $zip, string $entryName, int $maximumBytes): string
    {
        $stream = $zip->getStream($entryName);
        if ($stream === false) {
            throw new RuntimeException('The complete backup file manifest could not be read.');
        }

        $contents = '';
        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                    throw new RuntimeException('The complete backup file manifest could not be read completely.');
                }
                $contents .= $chunk;
                if (strlen($contents) > $maximumBytes) {
                    throw new RuntimeException('The complete backup file manifest exceeds the supported size.');
                }
            }
        } finally {
            fclose($stream);
        }

        return $contents;
    }

    private function streamArchiveEntry(ZipArchive $zip, string $entryName, ?string $destination): array
    {
        $input = $zip->getStream($entryName);
        if ($input === false) {
            throw new RuntimeException('A database or uploaded file could not be read from the complete backup.');
        }
        $output = null;
        if ($destination !== null) {
            $output = fopen($destination, 'wb');
            if ($output === false) {
                fclose($input);
                throw new RuntimeException('A verified backup file could not be staged for restoration.');
            }
        }

        $hash = hash_init('sha256');
        $bytes = 0;
        try {
            while (! feof($input)) {
                $chunk = fread($input, 65536);
                if ($chunk === false || ($chunk === '' && ! feof($input))) {
                    throw new RuntimeException('A database or uploaded file ended unexpectedly in the complete backup.');
                }
                if ($chunk === '') {
                    continue;
                }

                hash_update($hash, $chunk);
                $bytes += strlen($chunk);
                if (is_resource($output)) {
                    $this->writeAll($output, $chunk);
                }
            }
        } finally {
            fclose($input);
            if (is_resource($output)) {
                fclose($output);
            }
        }

        return [
            'size_bytes' => $bytes,
            'sha256' => hash_final($hash),
        ];
    }

    private function stagedFilePath(string $stageRoot, string $disk, string $relativePath): string
    {
        $directoryRelativePath = $disk.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, dirname($relativePath));
        if (dirname($relativePath) === '.') {
            $directoryRelativePath = $disk;
        }
        $directory = $this->ensureDirectory($stageRoot, $directoryRelativePath, 0700);

        return $directory.DIRECTORY_SEPARATOR.basename($relativePath);
    }

    private function installFile(
        string $disk,
        string $relativePath,
        string $source,
        ?string $backupRelativePath,
        array &$changes
    ): void {
        $root = Storage::disk($disk === 'private' ? 'local' : 'public')->path('');
        $directoryRelativePath = dirname($relativePath);
        $directory = $this->ensureDirectory(
            $root,
            $directoryRelativePath === '.' ? '' : str_replace('/', DIRECTORY_SEPARATOR, $directoryRelativePath),
            $disk === 'private' ? 0700 : 0755
        );
        $destination = $directory.DIRECTORY_SEPARATOR.basename($relativePath);
        if (is_link($destination) || (file_exists($destination) && ! is_file($destination))) {
            throw new RuntimeException('A restored uploaded-file destination is not a regular file.');
        }

        $sourceHash = hash_file('sha256', $source);
        if (! is_string($sourceHash)) {
            throw new RuntimeException('A staged uploaded file could not be verified before restoration.');
        }
        if (is_file($destination)) {
            $destinationHash = hash_file('sha256', $destination);
            if (is_string($destinationHash) && hash_equals($sourceHash, $destinationHash)) {
                return;
            }
        }

        $temporaryPath = tempnam($directory, '.hris-restore-new-');
        if ($temporaryPath === false) {
            throw new RuntimeException('A restored uploaded file could not be staged beside its destination.');
        }

        $backupPath = null;
        try {
            if (! copy($source, $temporaryPath)) {
                throw new RuntimeException('A verified uploaded file could not be copied into place.');
            }
            $temporaryHash = hash_file('sha256', $temporaryPath);
            if (! is_string($temporaryHash) || ! hash_equals($sourceHash, $temporaryHash)) {
                throw new RuntimeException('A restored uploaded file failed its post-copy integrity check.');
            }
            if (DIRECTORY_SEPARATOR !== '\\'
                && ! chmod($temporaryPath, $disk === 'private' ? 0600 : 0644)) {
                throw new RuntimeException('Restored uploaded-file permissions could not be restricted.');
            }

            if (is_file($destination)) {
                $backupPath = tempnam($directory, '.hris-restore-old-');
                if ($backupPath === false || ! unlink($backupPath)) {
                    throw new RuntimeException('The existing uploaded file could not be preserved for rollback.');
                }
                if (! rename($destination, $backupPath)) {
                    throw new RuntimeException('The existing uploaded file could not be preserved for rollback.');
                }
            }

            $changes[] = [
                'destination' => $destination,
                'backup_path' => $backupPath,
            ];
            if (! rename($temporaryPath, $destination)) {
                throw new RuntimeException('A verified uploaded file could not be installed.');
            }
        } finally {
            if (is_file($temporaryPath) && ! unlink($temporaryPath)) {
                Log::warning('A staged uploaded file from a restore could not be removed.', [
                    'path_hash' => hash('sha256', $temporaryPath),
                ]);
            }
        }
    }

    private function ensureDirectory(string $root, string $relativePath, int $mode): string
    {
        if (is_link($root)) {
            throw new RuntimeException('An uploaded-file storage root is a symbolic link.');
        }
        if (! is_dir($root) && ! mkdir($root, $mode, true) && ! is_dir($root)) {
            throw new RuntimeException('An uploaded-file storage root could not be created.');
        }
        $resolvedRoot = realpath($root);
        if (! is_string($resolvedRoot)) {
            throw new RuntimeException('An uploaded-file storage root could not be resolved.');
        }

        $cursor = $resolvedRoot;
        $segments = $relativePath === '' ? [] : explode(DIRECTORY_SEPARATOR, $relativePath);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_contains($segment, ':')) {
                throw new RuntimeException('A restored uploaded-file path is invalid.');
            }
            $cursor .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($cursor)) {
                throw new RuntimeException('A restored uploaded-file directory is a symbolic link.');
            }
            if (! is_dir($cursor) && ! mkdir($cursor, $mode) && ! is_dir($cursor)) {
                throw new RuntimeException('A restored uploaded-file directory could not be created.');
            }
            $resolved = realpath($cursor);
            if (! is_string($resolved) || ! $this->isPathWithin($resolved, $resolvedRoot)) {
                throw new RuntimeException('A restored uploaded-file directory is outside its storage root.');
            }
            $cursor = $resolved;
            if (DIRECTORY_SEPARATOR !== '\\' && ! chmod($cursor, $mode)) {
                throw new RuntimeException('Restored uploaded-file directory permissions could not be restricted.');
            }
        }

        return $cursor;
    }

    private function assertSafeFilePath(string $disk, string $relativePath, ?string $backupRelativePath): void
    {
        if (! in_array($disk, ['private', 'public'], true)
            || $relativePath === ''
            || str_contains($relativePath, '\\')
            || str_contains($relativePath, ':')
            || preg_match('/[\x00-\x1F]/', $relativePath) === 1
            || str_starts_with($relativePath, '/')) {
            throw new RuntimeException('The complete backup contains an unsafe uploaded-file path.');
        }

        $segments = explode('/', $relativePath);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException('The complete backup contains an unsafe uploaded-file path.');
            }
        }
        if ($disk === 'public' && ($segments[0] !== 'profile-photos' || count($segments) < 2)) {
            throw new RuntimeException('The complete backup contains an unsupported public file path.');
        }
        if ($disk === 'private'
            && is_string($backupRelativePath)
            && $this->isPathWithin($relativePath, $backupRelativePath)) {
            throw new RuntimeException('The complete backup cannot contain its own backup-storage directory.');
        }
    }

    private function relativePathIfWithin(string $path, string $root): ?string
    {
        $resolvedPath = realpath($path);
        $resolvedRoot = realpath($root);
        if (! is_string($resolvedPath) || ! is_string($resolvedRoot) || ! $this->isPathWithin($resolvedPath, $resolvedRoot)) {
            return null;
        }

        return str_replace(DIRECTORY_SEPARATOR, '/', substr($resolvedPath, strlen($resolvedRoot.DIRECTORY_SEPARATOR)));
    }

    private function assertSafeDirectoryRoot(string $path, bool $mustExist): void
    {
        if (is_link($path)) {
            throw new RuntimeException('A protected backup staging directory cannot be a symbolic link.');
        }
        if (! is_dir($path)) {
            if ($mustExist || ! mkdir($path, 0700, true)) {
                throw new RuntimeException('A protected backup staging directory is unavailable.');
            }
        }
    }

    private function isPathWithin(string $path, string $root): bool
    {
        $normalizedPath = strtolower(rtrim(str_replace('\\', '/', $path), '/'));
        $normalizedRoot = strtolower(rtrim(str_replace('\\', '/', $root), '/'));

        return $normalizedPath === $normalizedRoot
            || str_starts_with($normalizedPath, $normalizedRoot.'/');
    }

    private function writeAll($stream, string $contents): void
    {
        $offset = 0;
        while ($offset < strlen($contents)) {
            $written = fwrite($stream, substr($contents, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('A verified uploaded file could not be staged completely.');
            }
            $offset += $written;
        }
    }
}
