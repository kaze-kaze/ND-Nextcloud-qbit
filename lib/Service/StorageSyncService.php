<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Service;

use InvalidArgumentException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

class StorageSyncService {
    /** One copy_file_range() call handles at most 2 GiB; PHP would stream the rest of a larger request. */
    private const DIRECT_COPY_CHUNK = 1 << 30;

    private DownloadPathMapper $pathMapper;
    private \Closure $onProgress;

    public function __construct(
        private IRootFolder $rootFolder,
        private LoggerInterface $logger,
        private DownloaderConfig $config,
        private TaskOwnershipService $tasks
    ) {
        $this->pathMapper = new DownloadPathMapper();
    }

    public function sanitizeTargetFolder(?string $targetFolder): string {
        if ($targetFolder === null || trim($targetFolder) === '') {
            return '';
        }
        if (str_contains($targetFolder, "\0")) {
            throw new InvalidArgumentException('Invalid path: null byte detected');
        }

        $normalized = str_replace('\\', '/', $targetFolder);
        $segments = explode('/', trim($normalized, '/'));
        $cleanSegments = [];
        foreach ($segments as $segment) {
            $segment = trim($segment);
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw new InvalidArgumentException('Invalid path: path traversal detected');
            }
            if (preg_match('~[/\\\\\x00-\x1F\x7F]~', $segment)) {
                throw new InvalidArgumentException('Invalid characters in target path segment');
            }
            $cleanSegments[] = $segment;
        }

        return implode('/', $cleanSegments);
    }

    public function sanitizeFileName(string $filename): string {
        $clean = basename(str_replace('\\', '/', $filename));
        $clean = preg_replace('~[/\\\\\x00-\x1F\x7F]~', '', $clean);
        $clean = trim((string)$clean);
        if ($clean === '' || $clean === '.' || $clean === '..') {
            return 'download_' . time();
        }
        return $clean;
    }

    /**
     * Imports only the completed, selected files listed by the backend task.
     * Source files remain in the downloader directory for seeding and retries.
     *
     * @param ?callable $onProgress called frequently while the import is running
     */
    public function syncCompletedTask(string $userId, array $task, string $targetSubfolder = '', ?callable $onProgress = null): array {
        $this->onProgress = $onProgress === null ? static function (): void {
        } : $onProgress(...);
        $taskId = is_string($task['id'] ?? null) ? $task['id'] : '';
        $manifest = null;
        $activeFileId = null;

        try {
            if (($task['downloadComplete'] ?? false) !== true) {
                throw new RuntimeException('The download is not complete');
            }

            $targetFolder = $this->sanitizeTargetFolder($targetSubfolder);
            $context = $this->getTaskContext($userId, $task);
            $inputFiles = $this->getSelectedFiles($task, $context);
            $taskMeta = $context['taskMeta'];
            $storedManifest = $this->decodeManifest($taskMeta['import_manifest'] ?? null);

            if ($storedManifest === null) {
                $manifest = $this->createManifest($userId, $task, $context, $inputFiles, $targetFolder);
                $this->persistManifest($taskId, $manifest);
            } else {
                $manifest = $storedManifest;
                $this->assertManifestMatches($manifest, $context, $inputFiles, $targetFolder);
                $this->refreshManifestSources($manifest, $inputFiles);
            }

            $userFolder = $this->rootFolder->getUserFolder($userId);
            foreach (array_keys($manifest['files']) as $fileId) {
                $activeFileId = $fileId;
                ($this->onProgress)();
                $this->importOneFile($userFolder, $taskId, $manifest, $fileId);
            }

            $destination = $this->manifestDestination($manifest);
            $this->tasks->updateTask($taskId, ['destination' => $destination]);

            $resultFiles = [];
            foreach ($manifest['files'] as $fileId => $entry) {
                $resultFiles[] = [
                    'fileId' => $fileId,
                    'relativePath' => $entry['source']['relativePath'],
                    'destination' => $this->joinStoragePath($manifest['targetFolder'], implode('/', $entry['targetSegments'])),
                    'size' => $entry['source']['size'],
                    'sha256' => $entry['source']['sha256'],
                    'status' => $entry['status'],
                ];
            }

            return [
                'synced' => true,
                'destination' => $destination,
                'files' => $resultFiles,
                'fileName' => $manifest['rootMode'] ? $manifest['rootName'] : basename($destination),
                'folder' => $manifest['targetFolder'],
            ];
        } catch (Throwable $e) {
            if ($manifest !== null && $taskId !== '' && $activeFileId !== null
                && isset($manifest['files'][$activeFileId])
                && ($manifest['files'][$activeFileId]['status'] ?? '') !== 'imported') {
                if (($manifest['files'][$activeFileId]['status'] ?? '') === 'writing') {
                    // A partially written temporary file has no resume value (copies restart from the
                    // beginning) and would otherwise keep occupying the user's quota.
                    try {
                        if ($this->deleteTempFile($this->rootFolder->getUserFolder($userId), $manifest['files'][$activeFileId])) {
                            $manifest['files'][$activeFileId]['tempId'] = null;
                        }
                    } catch (Throwable) {
                        // Keep the original failure; a later retry or task removal cleans up again.
                    }
                }
                $manifest['files'][$activeFileId]['status'] = 'failed';
                unset($manifest['files'][$activeFileId]['lastError']);
                try {
                    $this->persistManifest($taskId, $manifest);
                } catch (Throwable) {
                    // Preserve the original failure while keeping sensitive details out of logs.
                }
            }

            $failure = $this->classifyFailure($e);
            $this->logger->error('Failed to import a completed download into Nextcloud storage', [
                'app' => 'nddownloader_qbit',
                'task' => $taskId !== '' ? $taskId : 'unknown',
                'exception' => get_class($e),
                'reason' => $failure['reason'],
                'detail' => $failure['detail'],
            ]);
            return [
                'synced' => false,
                'message' => $failure['message'],
                'error' => $failure['reason'],
            ];
        }
    }

    /**
     * Removes only regular files named by the backend task manifest.
     * The caller must first stop the backend task and confirm it no longer exists.
     */
    public function deleteSourceFiles(array $task): void {
        $taskId = is_string($task['id'] ?? null) ? $task['id'] : '';
        $failed = false;

        try {
            if ($taskId === '' || !is_array($task['files'] ?? null)) {
                throw new RuntimeException('Invalid task file manifest');
            }
            $taskMeta = $this->tasks->getTask($taskId);
            if ($taskMeta === null || !is_string($taskMeta['user_id'] ?? null)) {
                throw new RuntimeException('Task ownership record is missing');
            }

            $context = $this->getTaskContext($taskMeta['user_id'], $task, false);
            if (!$context['sourceExists']) {
                // A missing directory means nothing was staged, unless the downloader reported completed
                // data: then the directory is unreachable (unmounted or not permitted), not missing.
                foreach ($task['files'] as $file) {
                    if (is_array($file) && $this->isTruthyFlag($file['completed'] ?? null)
                        && is_numeric($file['size'] ?? null) && (int)$file['size'] > 0) {
                        throw new RuntimeException('Task source directory is unavailable');
                    }
                }
                return;
            }
            $sourceRoot = realpath($context['sourceLocalDir']);
            if ($sourceRoot === false) {
                throw new RuntimeException('Task source directory is unavailable');
            }

            $seen = [];
            foreach ($task['files'] as $file) {
                try {
                    if (!is_array($file)) {
                        throw new RuntimeException('Invalid task file entry');
                    }
                    $descriptor = $this->getFileDescriptor($file, $context, false);
                } catch (Throwable) {
                    // Entries that do not name a file inside the task directory (for example aria2's
                    // "[METADATA]" placeholder or an unnamed failed download) were never staged here.
                    continue;
                }
                try {
                    $backendPath = $descriptor['backendPath'];
                    if (isset($seen[$backendPath])) {
                        continue;
                    }
                    $seen[$backendPath] = true;

                    $localPath = $descriptor['localPath'];
                    $stat = $this->pathMapper->assertNoSymlinkComponents($localPath, false);
                    if ($stat === null) {
                        continue;
                    }
                    if (($stat['mode'] & 0170000) !== 0100000) {
                        throw new RuntimeException('Listed source is not a regular file');
                    }

                    $parentReal = realpath(dirname($localPath));
                    if ($parentReal === false || !$this->pathMapper->isWithin($parentReal, $sourceRoot)) {
                        throw new RuntimeException('Listed source is outside the task directory');
                    }

                    clearstatcache(true, $localPath);
                    $beforeUnlink = @lstat($localPath);
                    if ($beforeUnlink === false || ($beforeUnlink['mode'] & 0170000) !== 0100000
                        || !$this->sameFileIdentity($stat, $beforeUnlink)) {
                        throw new RuntimeException('Listed source changed during cleanup');
                    }
                    if (!@unlink($localPath)) {
                        throw new RuntimeException('Unable to remove listed source');
                    }
                } catch (Throwable) {
                    $failed = true;
                }
            }
        } catch (Throwable) {
            $failed = true;
        }

        if ($failed) {
            $this->logger->warning('Source cleanup left one or more listed files untouched', [
                'app' => 'nddownloader_qbit',
                'task' => $taskId !== '' ? $taskId : 'unknown',
            ]);
            throw new RuntimeException('Source cleanup failed; some listed files may remain');
        }
    }

    /**
     * Best-effort removal of unfinished temporary import files recorded in a task's import plan,
     * used when the task is removed or forgotten. Completed imports are never touched.
     */
    public function deleteImportLeftovers(array $record): void {
        try {
            $manifest = $this->decodeManifest($record['import_manifest'] ?? null);
            if ($manifest === null || !is_array($manifest['files'] ?? null) || !is_string($record['user_id'] ?? null)) {
                return;
            }
            $userFolder = $this->rootFolder->getUserFolder($record['user_id']);
            foreach ($manifest['files'] as $entry) {
                if (is_array($entry) && ($entry['status'] ?? '') !== 'imported') {
                    $this->deleteTempFile($userFolder, $entry);
                }
            }
        } catch (Throwable) {
            // Leftover cleanup must never block removing a task.
        }
    }

    /** Rescans a user storage path for compatibility with existing callers. */
    public function scanPath(string $userId, string $targetFolder = ''): array {
        try {
            $cleanFolder = $this->sanitizeTargetFolder($targetFolder);
            $userFolder = $this->rootFolder->getUserFolder($userId);
            $node = $this->resolveFolder($userFolder, $cleanFolder, false);
            if ($node === null) {
                $node = $userFolder;
            }

            $scanner = $node->getStorage()->getScanner();
            $scanner->scan($node->getInternalPath());
            return ['success' => true, 'path' => $cleanFolder];
        } catch (Throwable $e) {
            $this->logger->error('Failed to scan Nextcloud storage path', [
                'app' => 'nddownloader_qbit',
                'exception' => get_class($e),
            ]);
            return ['success' => false, 'error' => 'Storage scan failed.'];
        }
    }

    private function getTaskContext(string $userId, array $task, bool $requireSourceDir = true): array {
        $taskId = $task['id'] ?? null;
        $downloader = $task['downloader'] ?? null;
        $instanceId = $task['backendInstance'] ?? $task['backend_instance'] ?? null;
        $sourceDir = $task['sourceDir'] ?? $task['source_dir'] ?? null;
        if (!is_string($taskId) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $taskId)
            || !is_string($downloader) || !is_string($instanceId) || !is_string($sourceDir)) {
            throw new RuntimeException('Task identity is incomplete');
        }

        $taskMeta = $this->tasks->getTask($taskId);
        if ($taskMeta === null || ($taskMeta['user_id'] ?? null) !== $userId) {
            throw new RuntimeException('Task ownership could not be verified');
        }
        if (isset($taskMeta['downloader']) && $taskMeta['downloader'] !== $downloader) {
            throw new RuntimeException('Task backend does not match its ownership record');
        }

        $backend = $this->config->getBackend($downloader);
        $backendInstance = $backend['instanceId'] ?? null;
        if (!is_string($backendInstance) || $backendInstance === '' || $backendInstance !== $instanceId
            || ($taskMeta['backend_instance'] ?? null) !== $instanceId) {
            throw new RuntimeException('Task backend instance could not be verified');
        }

        $downloadDir = $this->pathMapper->normalizeAbsolutePath((string)($backend['downloadDir'] ?? ''));
        $localDir = $this->pathMapper->normalizeAbsolutePath((string)($backend['localDir'] ?? ''));
        $sourceDir = $this->pathMapper->normalizeAbsolutePath($sourceDir);
        $recordedSource = $taskMeta['source_dir'] ?? null;
        $expectedSource = rtrim($downloadDir, '/') . '/nddownloader_qbit/'
            . substr(hash('sha256', $userId), 0, 20) . '/' . $taskId;
        if ($sourceDir !== $expectedSource || $recordedSource !== $sourceDir) {
            throw new RuntimeException('Task source directory could not be verified');
        }

        $this->pathMapper->assertDirectory($localDir);
        $sourceLocalDir = $this->pathMapper->backendToLocalPath($sourceDir, $downloadDir, $localDir);
        // Symlinked components still fail here; only a missing directory is tolerated when allowed.
        $sourceExists = $requireSourceDir || $this->pathMapper->assertNoSymlinkComponents($sourceLocalDir, false) !== null;
        if ($sourceExists) {
            $this->pathMapper->assertDirectory($sourceLocalDir);
            $realLocalDir = realpath($localDir);
            $realSourceDir = realpath($sourceLocalDir);
            if ($realLocalDir === false || $realSourceDir === false
                || !$this->pathMapper->isWithin($realSourceDir, $realLocalDir) || $realSourceDir === $realLocalDir) {
                throw new RuntimeException('Task source directory is outside its configured mount');
            }
        }

        return [
            'taskId' => $taskId,
            'downloader' => $downloader,
            'instanceId' => $instanceId,
            'downloadDir' => $downloadDir,
            'localDir' => $localDir,
            'sourceDir' => $sourceDir,
            'sourceLocalDir' => $sourceLocalDir,
            'sourceExists' => $sourceExists,
            'taskMeta' => $taskMeta,
        ];
    }

    private function getSelectedFiles(array $task, array $context): array {
        if (!is_array($task['files'] ?? null) || $task['files'] === []) {
            throw new RuntimeException('Task file manifest is empty');
        }

        $selected = [];
        $seen = [];
        foreach ($task['files'] as $file) {
            if (!is_array($file)) {
                throw new RuntimeException('Task file manifest is invalid');
            }
            // Padding files (BEP 47 ".pad/<size>", older BitComet "_____padding_file_…") only align
            // pieces. aria2 lists them as ordinary, possibly identically named files; never import them.
            if (is_string($file['relativePath'] ?? null)
                && preg_match('~(?:^|/)(?:\.pad/[0-9]+|_____padding_file_[^/]*)$~D', $file['relativePath'])) {
                continue;
            }
            $isSelected = $this->isTruthyFlag($file['selected'] ?? null);
            if (!$isSelected) {
                continue;
            }
            if (!$this->isTruthyFlag($file['completed'] ?? null)) {
                throw new RuntimeException('A selected task file is not complete');
            }

            $size = $this->parseFileSize($file['size'] ?? null);
            $descriptor = $this->getFileDescriptor($file, $context, true);
            if ($descriptor['size'] !== $size) {
                throw new RuntimeException('Task file size does not match its manifest');
            }
            $fileId = hash('sha256', $context['downloader'] . "\0" . $context['instanceId'] . "\0"
                . $context['sourceDir'] . "\0" . $descriptor['relativePath']);
            if (isset($seen[$fileId])) {
                throw new RuntimeException('Task file manifest contains duplicate paths');
            }
            $seen[$fileId] = true;
            $descriptor['fileId'] = $fileId;
            $selected[$fileId] = $descriptor;
        }

        if ($selected === []) {
            throw new RuntimeException('Task has no selected files to import');
        }
        return $selected;
    }

    private function getFileDescriptor(array $file, array $context, bool $requireSize): array {
        $relativePath = $file['relativePath'] ?? null;
        $backendPath = $file['path'] ?? null;
        if (!is_string($relativePath) || !is_string($backendPath)) {
            throw new RuntimeException('Task file path is invalid');
        }

        $relativePath = $this->pathMapper->normalizeRelativePath($relativePath);
        $backendPath = $this->pathMapper->normalizeAbsolutePath($backendPath);
        $expectedBackendPath = rtrim($context['sourceDir'], '/') . '/' . $relativePath;
        if ($backendPath !== $expectedBackendPath) {
            throw new RuntimeException('Task file path is outside its source directory');
        }
        $localPath = $this->pathMapper->backendToLocalPath($backendPath, $context['downloadDir'], $context['localDir']);

        return [
            'relativePath' => $relativePath,
            'backendPath' => $backendPath,
            'localPath' => $localPath,
            'size' => $requireSize ? $this->parseFileSize($file['size'] ?? null) : null,
        ];
    }

    private function createManifest(string $userId, array $task, array $context, array $inputFiles, string $targetFolder): array {
        $prepared = [];
        foreach ($inputFiles as $fileId => $descriptor) {
            $stat = $this->statIdentity($this->pathMapper->assertRegularFile($descriptor['localPath']));
            if ($stat['size'] !== $descriptor['size']) {
                throw new RuntimeException('Task file size does not match its manifest');
            }
            $prepared[$fileId] = ['descriptor' => $descriptor, 'stat' => $stat];
        }

        $relativeParts = [];
        foreach ($prepared as $item) {
            $relativeParts[] = $this->safeRelativeSegments($item['descriptor']['relativePath']);
        }
        $rootMode = count($prepared) > 1;
        foreach ($relativeParts as $parts) {
            if (count($parts) > 1) {
                $rootMode = true;
            }
        }

        $commonPrefix = null;
        if ($rootMode) {
            foreach ($relativeParts as $parts) {
                if (count($parts) < 2) {
                    $commonPrefix = null;
                    break;
                }
                $prefix = $parts[0];
                if ($commonPrefix === null) {
                    $commonPrefix = $prefix;
                } elseif ($commonPrefix !== $prefix) {
                    $commonPrefix = null;
                    break;
                }
            }
        }

        $userFolder = $this->rootFolder->getUserFolder($userId);
        $targetNode = $this->resolveFolder($userFolder, $targetFolder, false);
        $rootBase = null;
        $rootName = null;
        if ($rootMode) {
            if ($commonPrefix !== null) {
                $rootBase = $commonPrefix;
            } else {
                $rootBase = $this->safeFileName((string)($task['name'] ?? 'download'));
            }
            $rootName = $this->chooseAvailableName($targetNode, $rootBase);
        }

        $manifestFiles = [];
        foreach ($prepared as $fileId => $item) {
            $parts = $relativeParts[array_search($fileId, array_keys($prepared), true)];
            if ($rootMode) {
                $insideRoot = $commonPrefix !== null ? array_slice($parts, 1) : $parts;
                if ($insideRoot === []) {
                    throw new RuntimeException('Task file path cannot be represented safely');
                }
                $targetSegments = array_merge([$rootName], $insideRoot);
            } else {
                $fileName = $this->safeFileName((string)end($parts));
                $fileName = $this->chooseAvailableName($targetNode, $fileName);
                $insideRoot = [$fileName];
                $targetSegments = [$fileName];
            }

            $manifestFiles[$fileId] = [
                'source' => [
                    'relativePath' => $item['descriptor']['relativePath'],
                    'path' => $item['descriptor']['backendPath'],
                    'size' => $item['descriptor']['size'],
                    'stat' => $item['stat'],
                    // Only streamed copies need a checksum; it is computed right before copying.
                    'sha256' => null,
                ],
                'pathUnderRoot' => $insideRoot,
                'targetSegments' => $targetSegments,
                'tempName' => '.nddownloader-' . bin2hex(random_bytes(16)) . '.tmp',
                'tempId' => null,
                'destinationId' => null,
                'status' => 'planned',
            ];
        }

        return [
            'version' => 1,
            'task' => [
                'downloader' => $context['downloader'],
                'backendInstance' => $context['instanceId'],
                'sourceDir' => $context['sourceDir'],
            ],
            'targetFolder' => $targetFolder,
            'rootMode' => $rootMode,
            'rootBase' => $rootBase,
            'rootName' => $rootName,
            'rootFolderId' => null,
            'commonPrefix' => $commonPrefix,
            'files' => $manifestFiles,
        ];
    }

    private function assertManifestMatches(array $manifest, array $context, array $inputFiles, string $targetFolder): void {
        if (($manifest['version'] ?? null) !== 1 || !is_array($manifest['files'] ?? null)
            || !is_array($manifest['task'] ?? null)
            || ($manifest['task']['downloader'] ?? null) !== $context['downloader']
            || ($manifest['task']['backendInstance'] ?? null) !== $context['instanceId']
            || ($manifest['task']['sourceDir'] ?? null) !== $context['sourceDir']) {
            throw new RuntimeException('Stored import plan does not match this task');
        }
        if (($manifest['targetFolder'] ?? null) !== $targetFolder) {
            throw new RuntimeException('Task import target changed after planning');
        }

        $storedIds = array_keys($manifest['files']);
        $inputIds = array_keys($inputFiles);
        sort($storedIds);
        sort($inputIds);
        if ($storedIds !== $inputIds) {
            throw new RuntimeException('Task file selection changed after planning');
        }

        foreach ($inputFiles as $fileId => $descriptor) {
            $entry = $manifest['files'][$fileId] ?? null;
            if (!is_array($entry) || !is_array($entry['source'] ?? null)
                || ($entry['source']['relativePath'] ?? null) !== $descriptor['relativePath']
                || ($entry['source']['path'] ?? null) !== $descriptor['backendPath']
                || ($entry['source']['size'] ?? null) !== $descriptor['size']) {
                throw new RuntimeException('Task file manifest changed after planning');
            }
        }
    }

    private function refreshManifestSources(array &$manifest, array $inputFiles): void {
        foreach ($inputFiles as $fileId => $descriptor) {
            $stat = $this->pathMapper->assertRegularFile($descriptor['localPath']);
            if ($this->statIdentity($stat) !== ($manifest['files'][$fileId]['source']['stat'] ?? null)) {
                throw new RuntimeException('Task source file changed after planning');
            }
        }
    }

    private function importOneFile(Folder $userFolder, string $taskId, array &$manifest, string $fileId): void {
        $entry = &$manifest['files'][$fileId];
        $targetFolder = $manifest['targetFolder'];
        $targetSegments = $entry['targetSegments'];
        $fileName = (string)end($targetSegments);

        if (($entry['status'] ?? '') === 'imported') {
            [$parent, $name] = $this->resolveFileParent($userFolder, $targetFolder, $manifest, $entry, false);
            if ($parent === null) {
                throw new RuntimeException('Imported destination was removed or changed');
            }
            $node = $parent->nodeExists($name) ? $parent->get($name) : null;
            if (!$node instanceof File || !$this->sameNodeId($node, $entry['destinationId'] ?? null)) {
                throw new RuntimeException('Imported destination was removed or changed');
            }
            $this->assertImportedFile($node, $entry['source']);
            return;
        }

        [$parent, $name] = $this->resolveFileParent($userFolder, $targetFolder, $manifest, $entry, true);
        if ($parent->nodeExists($name)) {
            $existing = $parent->get($name);
            $expectedId = $entry['destinationId'] ?? $entry['tempId'] ?? null;
            if ($existing instanceof File && $expectedId !== null && $this->sameNodeId($existing, $expectedId)) {
                $this->assertImportedFile($existing, $entry['source']);
                $entry['destinationId'] = $this->nodeId($existing);
                $entry['status'] = 'imported';
                $this->persistManifest($taskId, $manifest);
                return;
            }

            throw new RuntimeException('Destination path is already occupied');
        }

        $tempFile = $this->getOrCreateTempFile($parent, $taskId, $manifest, $fileId);
        // In-memory marker so a failure below removes the incomplete temporary file.
        $entry['status'] = 'writing';
        $backend = $this->config->getBackend($manifest['task']['downloader']);
        $sourcePath = $this->pathMapper->backendToLocalPath(
            (string)$entry['source']['path'],
            $this->pathMapper->normalizeAbsolutePath((string)$backend['downloadDir']),
            $this->pathMapper->normalizeAbsolutePath((string)$backend['localDir'])
        );
        if (!$this->copyDirectly($sourcePath, $tempFile, $parent, $entry['source']['stat'])) {
            if ($entry['source']['sha256'] === null) {
                $entry['source']['sha256'] = $this->hashSource($sourcePath, $entry['source']['stat']);
                $this->persistManifest($taskId, $manifest);
            }
            $expectedSize = (int)$entry['source']['size'];
            $expectedHash = (string)$entry['source']['sha256'];
            if (!$this->fileHasExpectedContent($tempFile, $expectedSize, $expectedHash)) {
                $this->writeSourceToVfs($sourcePath, $tempFile, $entry['source']['stat']);
                $this->assertFileContent($tempFile, $expectedSize, $expectedHash);
            }
        }

        $entry['status'] = 'written';
        $this->persistManifest($taskId, $manifest);

        if ($parent->nodeExists($name)) {
            $existing = $parent->get($name);
            if (!$existing instanceof File || !$this->sameNodeId($existing, $entry['tempId'])) {
                throw new RuntimeException('Destination path is already occupied');
            }
            $this->assertImportedFile($existing, $entry['source']);
            $entry['destinationId'] = $this->nodeId($existing);
            $entry['status'] = 'imported';
            $this->persistManifest($taskId, $manifest);
            return;
        }

        $moved = $tempFile->move(rtrim($parent->getPath(), '/') . '/' . $name);
        if (!$moved instanceof File) {
            $moved = $parent->nodeExists($name) ? $parent->get($name) : null;
        }
        if (!$moved instanceof File || !$this->sameNodeId($moved, $entry['tempId'])) {
            throw new RuntimeException('Unable to verify the completed storage import');
        }
        $entry['destinationId'] = $this->nodeId($moved);
        $entry['status'] = 'imported';
        $this->persistManifest($taskId, $manifest);
    }

    private function getOrCreateTempFile(Folder $parent, string $taskId, array &$manifest, string $fileId): File {
        $entry = &$manifest['files'][$fileId];
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $name = (string)$entry['tempName'];
            if ($parent->nodeExists($name)) {
                $candidate = $parent->get($name);
                // Without a recorded ID, the import was interrupted right after creating this randomly named, empty file.
                if ($candidate instanceof File && $entry['tempId'] === null && $candidate->getSize() === 0) {
                    $entry['tempId'] = $this->nodeId($candidate);
                    $this->persistManifest($taskId, $manifest);
                }
                if ($candidate instanceof File && $this->sameNodeId($candidate, $entry['tempId'])) {
                    return $candidate;
                }
                $entry['tempName'] = '.nddownloader-' . bin2hex(random_bytes(16)) . '.tmp';
                $entry['tempId'] = null;
                $entry['status'] = 'planned';
                $this->persistManifest($taskId, $manifest);
                continue;
            }

            $candidate = $parent->newFile($name);
            if (!$candidate instanceof File) {
                throw new RuntimeException('Unable to create a temporary storage file');
            }
            $entry['tempId'] = $this->nodeId($candidate);
            $entry['status'] = 'writing';
            $this->persistManifest($taskId, $manifest);
            return $candidate;
        }
        throw new RuntimeException('Unable to reserve a temporary storage file');
    }

    /** Deletes the temporary file recorded for an import plan entry, verifying its identity and name. */
    private function deleteTempFile(Folder $userFolder, array $entry): bool {
        $tempId = $entry['tempId'] ?? null;
        $tempName = $entry['tempName'] ?? null;
        if ($tempId === null || !is_string($tempName) || !preg_match('/^\.nddownloader-[a-f0-9]{32}\.tmp$/D', $tempName)) {
            return false;
        }
        try {
            $node = $this->findNodeById($userFolder, (string)$tempId);
            if (!$node instanceof File || basename($node->getPath()) !== $tempName) {
                return false;
            }
            $node->delete();
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function findNodeById(Folder $folder, string $id): ?Node {
        if (!preg_match('/^[1-9][0-9]*$/D', $id)) {
            return null;
        }
        if (method_exists($folder, 'getFirstNodeById')) {
            return $folder->getFirstNodeById((int)$id);
        }
        $nodes = $folder->getById((int)$id);
        if (is_array($nodes)) {
            return $nodes[0] ?? null;
        }
        return $nodes instanceof Node ? $nodes : null;
    }

    /**
     * Copies a source file inside the kernel when it shares a filesystem with the local Nextcloud storage.
     * XFS and Btrfs then share the data blocks, so even huge files are imported at once and use no extra space.
     *
     * This bypasses Nextcloud's storage wrappers. Quota is checked here. The Antivirus app would only see the
     * file in its background scan, so administrators have to allow direct imports when that app is active.
     *
     * @return bool false when the file has to be written through Nextcloud instead
     */
    private function copyDirectly(string $sourcePath, File $destination, Folder $parent, array $expectedStat): bool {
        $mode = $this->config->getDirectLocalImportMode();
        $storage = $destination->getStorage();
        if ($mode === 'no' || !$storage->isLocal() || !$destination->isUpdateable()
            || $storage->instanceOfStorage('OC\\Files\\Storage\\Wrapper\\Encryption')
            // Like Nextcloud's own local copies, leave storages with extra access rules to their wrappers.
            || $storage->instanceOfStorage('OCA\\GroupFolders\\ACL\\ACLStorageWrapper')
            || $storage->instanceOfStorage('OCA\\FilesAccessControl\\StorageWrapper')
            || ($mode !== 'yes' && $storage->instanceOfStorage('OCA\\Files_Antivirus\\AvirWrapper'))) {
            return false;
        }
        $targetPath = $storage->getLocalFile($destination->getInternalPath());
        $targetStat = is_string($targetPath) ? @lstat($targetPath) : false;
        if ($targetStat === false || ($targetStat['mode'] & 0170000) !== 0100000
            || (string)$targetStat['dev'] !== $expectedStat['dev']) {
            return false;
        }

        $size = $expectedStat['size'];
        // Only a quota limits the import: shared data blocks need no free disk space.
        if ($storage->instanceOfStorage('OC\\Files\\Storage\\Wrapper\\Quota') && $storage->getQuota() >= 0) {
            $free = $parent->getFreeSpace();
            // Negative values mean that no limit is known. A retry overwrites what it has already written.
            if ($free !== false && $free >= 0 && $free + $destination->getSize() < $size) {
                throw new RuntimeException('Not enough space for the storage import');
            }
        }

        $this->readSource($sourcePath, $expectedStat, function ($source) use ($targetPath, $size): void {
            $target = @fopen($targetPath, 'wb');
            if ($target === false) {
                throw new RuntimeException('Unable to write a storage file');
            }
            try {
                for ($copied = 0; $copied < $size; $copied += $bytes) {
                    $bytes = stream_copy_to_stream($source, $target, min(self::DIRECT_COPY_CHUNK, $size - $copied));
                    if (!$bytes) {
                        throw new RuntimeException('Unable to write a complete storage file');
                    }
                    ($this->onProgress)();
                }
            } finally {
                fclose($target);
            }
        });
        $storage->getUpdater()->update($destination->getInternalPath());
        return true;
    }

    private function writeSourceToVfs(string $sourcePath, File $destination, array $expectedStat): void {
        $this->readSource($sourcePath, $expectedStat, function ($source) use ($destination): void {
            ProgressStreamFilter::attach($source, $this->onProgress);
            $destination->putContent($source);
        });
    }

    private function hashSource(string $sourcePath, array $expectedStat): string {
        return $this->readSource($sourcePath, $expectedStat, function ($source) use ($expectedStat): string {
            ProgressStreamFilter::attach($source, $this->onProgress);
            $hashContext = hash_init('sha256');
            if (hash_update_stream($hashContext, $source) !== $expectedStat['size']) {
                throw new RuntimeException('Unable to read a listed task file');
            }
            return hash_final($hashContext);
        });
    }

    /** Passes the opened source file to a reader and verifies that it is the planned file before and after. */
    private function readSource(string $sourcePath, array $expectedStat, callable $reader): mixed {
        $stat = $this->pathMapper->assertRegularFile($sourcePath);
        if ($this->statIdentity($stat) !== $expectedStat) {
            throw new RuntimeException('Task source file changed during import');
        }

        $stream = @fopen($sourcePath, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Unable to read a listed task file');
        }
        try {
            $openedStat = fstat($stream);
            if ($openedStat === false || $this->statIdentity($openedStat) !== $expectedStat
                || ($openedStat['mode'] & 0170000) !== 0100000) {
                throw new RuntimeException('Task source file changed during import');
            }

            $result = $reader($stream);
            // Nextcloud storage implementations may consume and close the input stream.
            $afterRead = is_resource($stream) ? fstat($stream) : $openedStat;
            clearstatcache(true, $sourcePath);
            $afterPath = @lstat($sourcePath);
            if ($afterRead === false || $afterPath === false
                || $this->statIdentity($afterRead) !== $expectedStat
                || $this->statIdentity($afterPath) !== $expectedStat) {
                throw new RuntimeException('Task source file changed during import');
            }
            return $result;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /** Files copied directly have no checksum; their recorded node identity and size are checked instead. */
    private function assertImportedFile(File $file, array $source): void {
        if ($source['sha256'] !== null) {
            $this->assertFileContent($file, (int)$source['size'], (string)$source['sha256']);
        } elseif ($file->getSize() !== $source['size']) {
            throw new RuntimeException('Storage file content does not match the task source');
        }
    }

    private function assertFileContent(File $file, int $expectedSize, string $expectedHash): void {
        $actual = $this->hashVfsFile($file);
        if ($actual['size'] !== $expectedSize || !hash_equals($expectedHash, $actual['sha256'])) {
            throw new RuntimeException('Storage file content does not match the task source');
        }
    }

    private function fileHasExpectedContent(File $file, int $expectedSize, string $expectedHash): bool {
        try {
            $this->assertFileContent($file, $expectedSize, $expectedHash);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function hashVfsFile(File $file): array {
        $stream = $file->fopen('r');
        if (!is_resource($stream)) {
            throw new RuntimeException('Unable to verify a storage file');
        }
        try {
            ProgressStreamFilter::attach($stream, $this->onProgress);
            $hashContext = hash_init('sha256');
            $bytes = hash_update_stream($hashContext, $stream);
            if ($bytes === false) {
                throw new RuntimeException('Unable to verify a storage file');
            }
            return ['size' => $bytes, 'sha256' => hash_final($hashContext)];
        } finally {
            fclose($stream);
        }
    }

    private function resolveFileParent(
        Folder $userFolder,
        string $targetFolder,
        array &$manifest,
        array $entry,
        bool $create
    ): array {
        $baseFolder = $this->resolveFolder($userFolder, $targetFolder, $create);
        if ($baseFolder === null) {
            throw new RuntimeException('Storage destination folder is unavailable');
        }

        $segments = $entry['targetSegments'];
        if ($manifest['rootMode']) {
            $rootFolder = $this->ensureTaskRootFolder($userFolder, $manifest, $create);
            if (!$rootFolder instanceof Folder) {
                throw new RuntimeException('Storage destination folder is unavailable');
            }
            $segments = array_slice($segments, 1);
            if ($segments === []) {
                throw new RuntimeException('Task destination path is invalid');
            }
            $baseFolder = $rootFolder;
        }

        $name = (string)array_pop($segments);
        foreach ($segments as $segment) {
            if ($baseFolder->nodeExists($segment)) {
                $node = $baseFolder->get($segment);
                if (!$node instanceof Folder) {
                    throw new RuntimeException('A destination path component is not a folder');
                }
                $baseFolder = $node;
            } elseif ($create) {
                $baseFolder = $baseFolder->newFolder($segment);
            } else {
                return [null, $name];
            }
        }

        return [$baseFolder, $name];
    }

    private function ensureTaskRootFolder(Folder $userFolder, array &$manifest, bool $create): ?Folder {
        if (!$manifest['rootMode']) {
            return null;
        }

        $targetFolder = $this->resolveFolder($userFolder, $manifest['targetFolder'], $create);
        if ($targetFolder === null) {
            return null;
        }

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $rootName = (string)$manifest['rootName'];
            if ($targetFolder->nodeExists($rootName)) {
                if ($manifest['rootFolderId'] === null) {
                    if (!$create) {
                        return null;
                    }
                    $this->replanUnwrittenTaskRoot($targetFolder, $manifest);
                    continue;
                }
                $node = $targetFolder->get($rootName);
                if (!$node instanceof Folder) {
                    if (!$create) {
                        return null;
                    }
                    throw new RuntimeException('Destination path is already occupied');
                }
                if (!$this->sameNodeId($node, $manifest['rootFolderId'])) {
                    throw new RuntimeException('Task destination folder changed after planning');
                }
                return $node;
            }

            if (!$create) {
                return null;
            }
            if ($manifest['rootFolderId'] !== null) {
                throw new RuntimeException('Task destination folder was removed');
            }

            try {
                $node = $targetFolder->newFolder($rootName);
            } catch (Throwable) {
                throw new RuntimeException('Destination path is already occupied');
            }
            $manifest['rootFolderId'] = $this->nodeId($node);
            $this->persistManifest((string)($manifest['taskId'] ?? ''), $manifest);
            return $node;
        }

        throw new RuntimeException('Unable to reserve the task destination folder');
    }

    private function replanUnwrittenTaskRoot(Folder $targetFolder, array &$manifest): void {
        foreach ($manifest['files'] as $entry) {
            if (($entry['tempId'] ?? null) !== null || ($entry['destinationId'] ?? null) !== null
                || !in_array($entry['status'] ?? null, ['planned', 'failed'], true)) {
                throw new RuntimeException('Destination path is already occupied');
            }
        }

        // The unrecorded root may belong to the user. Leave it untouched and
        // persist all replacement paths before creating any new destination node.
        $manifest['rootName'] = $this->chooseAvailableName($targetFolder, (string)$manifest['rootBase']);
        foreach ($manifest['files'] as &$entry) {
            $entry['targetSegments'] = array_merge([$manifest['rootName']], $entry['pathUnderRoot']);
        }
        unset($entry);
        $this->persistManifest((string)$manifest['taskId'], $manifest);
    }

    private function resolveFolder(Folder $userFolder, string $path, bool $create): ?Folder {
        $folder = $userFolder;
        if ($path === '') {
            return $folder;
        }

        foreach (explode('/', $path) as $segment) {
            if ($folder->nodeExists($segment)) {
                $node = $folder->get($segment);
                if (!$node instanceof Folder) {
                    throw new RuntimeException('A destination path component is not a folder');
                }
                $folder = $node;
            } elseif ($create) {
                $folder = $folder->newFolder($segment);
            } else {
                return null;
            }
        }
        return $folder;
    }

    private function chooseAvailableName(?Folder $folder, string $baseName): string {
        if ($folder === null || !$folder->nodeExists($baseName)) {
            return $baseName;
        }

        $info = pathinfo($baseName);
        $extension = isset($info['extension']) && $info['extension'] !== '' ? '.' . $info['extension'] : '';
        $stem = $info['filename'] ?? $baseName;
        for ($counter = 1; $counter <= 10000; $counter++) {
            $candidate = $stem . ' (' . $counter . ')' . $extension;
            if (!$folder->nodeExists($candidate)) {
                return $candidate;
            }
        }
        throw new RuntimeException('Unable to choose a collision-free destination name');
    }

    private function safeRelativeSegments(string $relativePath): array {
        $segments = explode('/', $relativePath);
        return array_map(fn (string $segment): string => $this->safeFileName($segment), $segments);
    }

    private function safeFileName(string $name): string {
        $safe = preg_replace('~[/\\\\\x00-\x1F\x7F]~', '', $name);
        $safe = trim((string)$safe);
        if ($safe === '' || $safe === '.' || $safe === '..') {
            return 'download';
        }
        return $safe;
    }

    private function decodeManifest(mixed $raw): ?array {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw)) {
            throw new RuntimeException('Stored import plan is invalid');
        }
        try {
            $manifest = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new RuntimeException('Stored import plan is invalid');
        }
        if (!is_array($manifest)) {
            throw new RuntimeException('Stored import plan is invalid');
        }
        return $manifest;
    }

    private function persistManifest(string $taskId, array &$manifest): void {
        if ($taskId === '') {
            throw new RuntimeException('Task identity is incomplete');
        }
        $manifest['taskId'] = $taskId;
        $encoded = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->tasks->updateTask($taskId, ['import_manifest' => $encoded]);
    }

    private function manifestDestination(array $manifest): string {
        $path = $manifest['rootMode']
            ? (string)$manifest['rootName']
            : implode('/', $manifest['files'][array_key_first($manifest['files'])]['targetSegments']);
        return $this->joinStoragePath($manifest['targetFolder'], $path);
    }

    private function joinStoragePath(string $folder, string $path): string {
        return $folder === '' ? $path : $folder . '/' . $path;
    }

    /**
     * Identity of a source file. ctime is deliberately excluded: permission fixes (chmod/chown)
     * change it without touching content, and content itself is verified by SHA-256.
     */
    private function statIdentity(array $stat): array {
        foreach (['dev', 'ino', 'size', 'mtime'] as $key) {
            if (!array_key_exists($key, $stat)) {
                throw new RuntimeException('Unable to verify source file identity');
            }
        }
        return [
            'dev' => (string)$stat['dev'],
            'ino' => (string)$stat['ino'],
            'size' => (int)$stat['size'],
            'mtime' => (string)$stat['mtime'],
        ];
    }

    private function sameFileIdentity(array $left, array $right): bool {
        try {
            return $this->statIdentity($left) === $this->statIdentity($right);
        } catch (Throwable) {
            return false;
        }
    }

    private function nodeId(Node $node): string {
        $id = $node->getId();
        if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]*$/D', (string)$id)) {
            throw new RuntimeException('Unable to verify storage node identity');
        }
        return (string)$id;
    }

    private function sameNodeId(Node $node, mixed $expectedId): bool {
        return $expectedId !== null && $this->nodeId($node) === (string)$expectedId;
    }

    private function isTruthyFlag(mixed $value): bool {
        return $value === true || $value === 1 || $value === '1';
    }

    private function parseFileSize(mixed $size): int {
        if (is_int($size) && $size >= 0) {
            return $size;
        }
        if (is_string($size) && preg_match('/^(0|[1-9][0-9]*)$/D', $size)) {
            $parsed = filter_var($size, FILTER_VALIDATE_INT);
            if ($parsed !== false && $parsed >= 0) {
                return $parsed;
            }
        }
        throw new RuntimeException('Task file size is invalid');
    }

    private function classifyFailure(Throwable $error): array {
        $probe = strtolower(get_class($error) . ' ' . $error->getMessage());
        if (preg_match('/quota|not enough space|notenoughspace|no space left|storage full|not_enough_space/', $probe)) {
            return [
                'reason' => 'quota_exceeded',
                'detail' => 'quota or storage capacity limit',
                'message' => 'Nextcloud storage quota was exceeded. Free storage space and retry.',
            ];
        }
        if (str_contains($probe, 'not complete') || str_contains($probe, 'selected files to import')) {
            return [
                'reason' => 'file_incomplete',
                'detail' => 'download or selected file is incomplete',
                'message' => 'The download or a selected file is incomplete. Wait for completion and retry.',
            ];
        }
        if (str_contains($probe, 'already occupied') || str_contains($probe, 'destination folder changed')
            || str_contains($probe, 'destination was removed or changed')) {
            return [
                'reason' => 'destination_conflict',
                'detail' => 'planned destination is occupied or changed',
                'message' => 'The planned destination name is occupied or changed. Resolve the conflict and retry.',
            ];
        }
        if (str_contains($probe, 'source file changed') || str_contains($probe, 'selection changed')
            || str_contains($probe, 'manifest changed') || str_contains($probe, 'source file identity')) {
            return [
                'reason' => 'source_changed',
                'detail' => 'task source or selection changed, or its identity could not be verified',
                'message' => 'A source file or the task selection changed after planning. Refresh the task and retry.',
            ];
        }
        if ($error instanceof InvalidArgumentException || str_contains($probe, 'path traversal')
            || str_contains($probe, 'invalid path') || str_contains($probe, 'invalid relative download path')
            || str_contains($probe, 'target path')) {
            return [
                'reason' => 'invalid_destination',
                'detail' => 'destination path failed validation',
                'message' => 'The destination folder is invalid. Choose a folder inside your Nextcloud files.',
            ];
        }
        if (str_contains($probe, 'ownership') || str_contains($probe, 'backend instance')
            || str_contains($probe, 'task identity') || str_contains($probe, 'task source directory could not be verified')) {
            return [
                'reason' => 'task_identity',
                'detail' => 'task ownership or backend identity could not be verified',
                'message' => 'Task ownership or downloader configuration could not be verified. Refresh the task and check its backend.',
            ];
        }
        if (str_contains($probe, 'download path') || str_contains($probe, 'source directory')
            || str_contains($probe, 'listed source') || str_contains($probe, 'unable to read')
            || str_contains($probe, 'regular file') || str_contains($probe, 'symbolic link')) {
            return [
                'reason' => 'source_unavailable',
                'detail' => 'listed source is missing, unreadable, or unsafe',
                'message' => 'A listed source file is unavailable or unsafe. Check the downloader mount and task file list, then retry.',
            ];
        }
        if (str_contains($probe, 'permission') || str_contains($probe, 'not permitted')
            || str_contains($probe, 'unable to create') || str_contains($probe, 'storage file')
            || str_contains($probe, 'storage destination')) {
            return [
                'reason' => 'storage_access',
                'detail' => 'Nextcloud storage operation was denied or unavailable',
                'message' => 'Nextcloud could not write or verify the destination. Check storage permissions and retry.',
            ];
        }

        return [
            'reason' => 'storage_error',
            'detail' => 'unclassified storage import failure',
            'message' => 'Storage import failed. Check Nextcloud storage health and retry.',
        ];
    }
}
