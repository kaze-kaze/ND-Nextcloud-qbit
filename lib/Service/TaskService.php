<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Service;

use InvalidArgumentException;
use OCA\NdDownloaderQbit\BackgroundJob\ImportTaskJob;
use OCA\NdDownloaderQbit\Downloader\DownloaderInterface;
use OCA\NdDownloaderQbit\Downloader\DownloaderRejectedException;
use OCA\NdDownloaderQbit\Downloader\DuplicateDownloadException;
use OCP\BackgroundJob\IJobList;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

class TaskService {
    /** Failed imports retry with backoff (about five hours in total), then wait for a manual retry. */
    public const MAX_AUTOMATIC_IMPORT_ATTEMPTS = 10;
    private const PAUSED_RETRY_DELAY = 315360000;
    /** Delay before re-checking a downloader that could not be reached or verified. */
    private const REFRESH_RETRY_DELAY = 300;
    /** Delay before retrying an import whose target folder is used by another import. */
    private const BUSY_FOLDER_DELAY = 60;
    /** Time after which an import that stopped reporting progress may be started again. */
    private const IMPORT_LEASE = 600;
    private const LEASE_RENEWAL_INTERVAL = 60;

    public function __construct(
        private DownloaderRegistry $downloaders,
        private DownloaderConfig $config,
        private TaskOwnershipService $tasks,
        private StorageSyncService $storage,
        private TaskInputService $inputs,
        private IRootFolder $rootFolder,
        private ILockingProvider $locks,
        private IJobList $jobs,
        private LoggerInterface $logger
    ) {
    }

    public function create(string $userId, array $input, ?string $downloader = null, string $targetFolder = ''): array {
        $downloader = $downloader ?: $this->config->getDefaultDownloader();
        $client = $this->downloaders->get($downloader);
        $prepared = $this->inputs->prepare($input, $downloader);
        $targetFolder = $this->storage->sanitizeTargetFolder($targetFolder);
        $this->validateDestination($userId, $targetFolder);
        return $this->locked('submission', function () use ($userId, $prepared, $downloader, $client, $targetFolder): array {
            $settings = $this->config->getBackend($downloader);
            $max = (int)$this->config->getPolicy('maxActiveTasksPerUser', 5);
            if ($max > 0) {
                $records = [];
                foreach ($this->tasks->getUserTasks($userId) as $existing) {
                    $records[$existing['task_id']] = $existing;
                }
                $active = array_filter($this->list($userId), fn (array $task): bool =>
                    $task['status'] !== 'legacy' && !$task['downloadComplete']
                    && !in_array($task['status'], ['error', 'missing'], true)
                    // Tasks of a disabled or reconfigured downloader cannot progress; never let them lock a user out.
                    && !(isset($records[$task['id']]) && $this->isDetached($records[$task['id']])));
                if (count($active) >= $max) {
                    throw new TaskException('Active download limit reached (' . $max . ')', 429);
                }
            }
            $id = bin2hex(random_bytes(16));
            $reference = bin2hex(random_bytes(16));
            $sourceDir = $settings['downloadDir'] . '/nddownloader_qbit/' . substr(hash('sha256', $userId), 0, 20) . '/' . $id;
            $record = [
                'task_id' => $id, 'user_id' => $userId, 'target_folder' => $targetFolder,
                'created_at' => time(), 'updated_at' => time(), 'synced' => false,
                'downloader' => $downloader, 'backend_id' => null, 'backend_instance' => $settings['instanceId'],
                'source_dir' => $sourceDir, 'submission_ref' => $reference,
                'task_name' => $prepared['filename'] !== '' ? $prepared['filename'] : 'New download',
                'task_status' => 'submitting', 'import_state' => 'pending', 'import_error' => '',
                'retry_count' => 0, 'next_attempt' => 0, 'delete_pending' => false, 'delete_files' => false,
            ];
            // Record intent before contacting a daemon so ambiguous network failures are recoverable.
            $this->tasks->createTask($record);
            try {
                $submission = $client->submit($prepared, $sourceDir, $reference);
            } catch (DuplicateDownloadException $e) {
                $this->tasks->deleteTask($id);
                $existing = $this->tasks->findByBackend($downloader, $settings['instanceId'], $e->getBackendId());
                if ($existing && $existing['user_id'] === $userId && !$existing['delete_pending']) {
                    return $this->get($userId, $existing['task_id']);
                }
                throw new TaskException('This torrent is already managed by the downloader; it cannot be assigned to this user');
            } catch (InvalidArgumentException $e) {
                $this->tasks->deleteTask($id);
                throw $e;
            } catch (DownloaderRejectedException $e) {
                // The downloader refused the request or was never reached, so no remote task exists.
                $this->tasks->deleteTask($id);
                $reason = $this->safeError($e);
                $this->logger->warning('Downloader rejected a submission', ['app' => 'nddownloader_qbit', 'task' => $id, 'reason' => $reason]);
                throw new TaskException($reason, 502);
            } catch (\Throwable $e) {
                $this->logger->warning('Downloader submission could not be confirmed', ['app' => 'nddownloader_qbit', 'task' => $id]);
                $this->tasks->updateTask($id, ['import_error' => 'Submission not confirmed; checking the downloader before retrying']);
                $this->jobs->add(ImportTaskJob::class, ['taskId' => $id]);
                return $this->get($userId, $id);
            }
            // The downloader accepted the submission; failures from here on leave the task for reconciliation.
            try {
                if (!empty($submission['backendId'])) {
                    $remote = $client->fetchTask((string)$submission['backendId']);
                    if ($remote !== null) {
                        if (!$this->usesAssignedDirectory($record, $remote)) {
                            throw new TaskException('Downloader task does not use the assigned directory');
                        }
                        $this->bindBackend($record, (string)$submission['backendId']);
                        $record['backend_id'] = (string)$submission['backendId'];
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Downloader submission could not be confirmed', ['app' => 'nddownloader_qbit', 'task' => $id]);
                $this->tasks->updateTask($id, ['import_error' => 'Submission not confirmed; checking the downloader before retrying']);
            }
            $this->jobs->add(ImportTaskJob::class, ['taskId' => $id]);
            return $this->get($userId, $id);
        });
    }

    public function list(string $userId): array {
        $records = $this->tasks->getUserTasks($userId);
        $groups = [];
        foreach ($records as $record) {
            if ($record['downloader'] !== 'legacy') {
                $key = $record['downloader'] . ':' . $record['backend_instance'];
                $groups[$key][] = $record;
            }
        }
        $remote = [];
        $unavailable = [];
        foreach ($groups as $key => $group) {
            try {
                $client = $this->clientFor($group[0]);
                $ids = array_values(array_filter(array_column($group, 'backend_id')));
                $remote[$key] = $ids === [] ? [] : $client->fetchTasks($ids);
            } catch (\Throwable $e) {
                $unavailable[$key] = true;
            }
        }
        $result = [];
        foreach ($records as $record) {
            $key = $record['downloader'] . ':' . $record['backend_instance'];
            $data = $remote[$key][$record['backend_id'] ?? ''] ?? null;
            if ($data !== null && !$this->usesAssignedDirectory($record, $data)) {
                $data = null;
                $unavailable[$key . ':' . $record['task_id']] = true;
            }
            $result[] = $this->present($record, $data, !isset($unavailable[$key]) && !isset($unavailable[$key . ':' . $record['task_id']]));
        }
        return $result;
    }

    public function get(string $userId, string $id): array {
        $record = $this->owned($userId, $id);
        if ($record['downloader'] === 'legacy') {
            return $this->present($record, null);
        }
        try {
            $client = $this->clientFor($record);
            $data = $record['backend_id'] ? $client->fetchTask($record['backend_id']) : $client->findSubmission($record['submission_ref']);
            if ($data !== null && !$this->usesAssignedDirectory($record, $data)) {
                return $this->present($record, null, false);
            }
            return $this->present($record, $data);
        } catch (\Throwable $e) {
            return $this->present($record, null, false);
        }
    }

    public function control(string $userId, string $id, string $action): array {
        return $this->locked('task:' . $id, function () use ($userId, $id, $action): array {
            $record = $this->ownedIdle($userId, $id);
            if ($record['delete_pending']) {
                throw new TaskException('Task removal is in progress');
            }
            $data = $this->refresh($record);
            if (!$data) {
                throw new TaskException('Task is not available in the downloader');
            }
            $client = $this->clientFor($record);
            if ($action === 'pause') {
                $client->pause($record['backend_id']);
            } elseif ($action === 'resume') {
                $client->resume($record['backend_id']);
            } else {
                throw new InvalidArgumentException('Unsupported task action');
            }
            return $this->get($userId, $id);
        });
    }

    public function queueImport(string $userId, string $id): array {
        return $this->locked('task:' . $id, function () use ($userId, $id): array {
            $record = $this->ownedIdle($userId, $id);
            if ($record['delete_pending'] || $record['downloader'] === 'legacy') {
                throw new TaskException('This task cannot be imported');
            }
            if ($record['import_state'] !== 'imported') {
                $data = $this->refresh($record);
                if (!$data || empty($data['downloadComplete'])) {
                    throw new TaskException('Download is not complete or is still being checked or moved');
                }
                $this->tasks->updateTask($id, ['import_state' => 'pending', 'import_error' => '', 'retry_count' => 0, 'next_attempt' => 0]);
                $this->jobs->add(ImportTaskJob::class, ['taskId' => $id]);
            }
            return $this->get($userId, $id);
        });
    }

    public function remove(string $userId, string $id, bool $deleteFiles): bool {
        return $this->locked('task:' . $id, function () use ($userId, $id, $deleteFiles): bool {
            $record = $this->ownedIdle($userId, $id);
            if ($record['downloader'] === 'legacy') {
                if ($deleteFiles) {
                    throw new TaskException('Legacy records can only be removed without deleting files');
                }
                $this->tasks->deleteTask($id);
                return true;
            }
            // Preserve a file manifest before removing the remote record.
            try {
                $data = $this->refresh($record);
            } catch (\Throwable $e) {
                throw new TaskException('The downloader is unavailable or no longer manages this task. Use "Forget" to remove it from the list; staged source files are kept.');
            }
            if (!$record['backend_id'] && time() - (int)$record['created_at'] < 180) {
                throw new TaskException('Submission is still being reconciled; try again shortly');
            }
            if ($deleteFiles && empty($data['files']) && empty($record['source_manifest'])) {
                throw new TaskException('Cannot delete source files without a verified file manifest');
            }
            $this->tasks->updateTask($id, ['delete_pending' => true, 'delete_files' => $deleteFiles,
                'import_error' => '', 'retry_count' => 0, 'next_attempt' => 0]);
            // Removal has its own retry lifecycle, independent of a previous import failure.
            $this->jobs->add(ImportTaskJob::class, ['taskId' => $id]);
            $record = $this->tasks->getTask($id);
            try {
                $this->finishRemoval($record);
            } catch (\Throwable $e) {
                $this->tasks->updateTask($id, ['import_error' => $this->safeError($e)]);
                $this->logger->warning('Download removal will be retried', ['app' => 'nddownloader_qbit', 'task' => $id]);
            }
            return $this->tasks->getTask($id) === null;
        });
    }

    /**
     * Drops the task record when Remove cannot complete: the downloader cannot be used for the task,
     * or a removal is stuck. If the downloader can still be reached, its task is stopped and removed
     * too, so no ownerless download keeps running; staged source files are always kept.
     */
    public function forget(string $userId, string $id): void {
        $this->locked('task:' . $id, function () use ($userId, $id): void {
            $record = $this->ownedIdle($userId, $id);
            if ($record['downloader'] !== 'legacy') {
                if (!$record['delete_pending']) {
                    // Same check as Remove: a task the downloader still reports must be removed normally.
                    try {
                        $data = $this->refresh($record);
                    } catch (\Throwable) {
                        $data = null;
                    }
                    if ($data !== null) {
                        throw new TaskException('This task is still managed by the downloader; use Remove instead');
                    }
                }
                $this->stopDownloaderTasks($record);
            }
            $this->storage->deleteImportLeftovers($record);
            $this->tasks->deleteTask($id);
        });
    }

    /**
     * Downloader cleanup for Forget; never deletes files. Unreachable or moved tasks are left alone,
     * but a task that is still stopping blocks Forget so it cannot be left running without an owner.
     */
    private function stopDownloaderTasks(array $record): void {
        try {
            $client = $this->clientFor($record);
        } catch (\Throwable) {
            return; // Disabled or reconfigured downloader: it cannot be reached from here.
        }
        $removalAttempted = false;
        try {
            $stopped = $this->removeDownloaderTasks($record, $client, $removalAttempted);
        } catch (TaskException) {
            return; // The task was moved elsewhere in the downloader; leave it alone.
        } catch (\Throwable) {
            if ($removalAttempted) {
                throw new TaskException('Unable to confirm downloader task removal; try Forget again shortly');
            }
            // Listing failed (for example an oversized or malformed file list): stop the bound task only
            // if a lightweight lookup confirms it is still this record's task in its assigned directory.
            if (!$record['backend_id']) {
                return;
            }
            try {
                $saveDir = $client->fetchSaveDir((string)$record['backend_id']);
            } catch (\Throwable) {
                return; // Unreachable before any removal attempt: keep the offline rescue path.
            }
            if ($saveDir === null || rtrim($saveDir, '/') !== rtrim((string)$record['source_dir'], '/')) {
                return;
            }
            try {
                $client->remove((string)$record['backend_id']);
                $stopped = $client->fetchSaveDir((string)$record['backend_id']) === null;
            } catch (\Throwable) {
                throw new TaskException('Unable to confirm downloader task removal; try Forget again shortly');
            }
        }
        if (!$stopped) {
            throw new TaskException('The downloader is still stopping this task; try Forget again in a moment');
        }
    }

    public function poll(): void {
        foreach ($this->tasks->getPendingTasks() as $record) {
            $this->jobs->add(ImportTaskJob::class, ['taskId' => $record['task_id']]);
        }
    }

    public function process(string $id): void {
        try {
            $this->locked('task:' . $id, function () use ($id): void {
                $record = $this->tasks->getTask($id);
                if (!$record || $record['downloader'] === 'legacy' || (int)$record['next_attempt'] > time()) {
                    return;
                }
                if ($record['delete_pending']) {
                    try {
                        $this->finishRemoval($record);
                    } catch (\Throwable $e) {
                        $attempts = (int)$record['retry_count'] + 1;
                        $this->tasks->updateTask($id, ['import_error' => $this->safeError($e),
                            'retry_count' => $attempts, 'next_attempt' => time() + min(3600, 60 * (2 ** min($attempts, 6)))]);
                    }
                    return;
                }
                if ($record['import_state'] === 'imported') {
                    return;
                }
                try {
                    $data = $this->refresh($record);
                } catch (\Throwable $e) {
                    // An unreachable or reconfigured downloader is not an import failure: keep checking
                    // without consuming the automatic import retry budget or exposing transport details.
                    // A disabled or reconfigured downloader needs no network check, so it is re-checked hourly.
                    $fields = ['next_attempt' => time() + ($this->isDetached($record) ? 3600 : self::REFRESH_RETRY_DELAY)];
                    if ($e instanceof TaskException) {
                        $fields += ['import_state' => 'failed', 'import_error' => $this->safeError($e)];
                    }
                    $this->tasks->updateTask($id, $fields);
                    return;
                }
                if (!$data || empty($data['downloadComplete'])) {
                    $fields = ['next_attempt' => time() + 60];
                    if ($record['import_state'] === 'failed' && (int)$record['retry_count'] === 0) {
                        // The downloader error shown earlier no longer applies (import failures set retry_count).
                        $fields += ['import_state' => 'pending', 'import_error' => ''];
                    }
                    $this->tasks->updateTask($id, $fields);
                    return;
                }
                $targetFolder = $record['target_folder'] ?? '';
                $folderLock = 'destination:' . $record['user_id'] . ':' . $targetFolder;
                try {
                    $task = array_replace($data, [
                        'id' => $id, 'downloader' => $record['downloader'], 'sourceDir' => $record['source_dir'],
                        'backendInstance' => $record['backend_instance'],
                    ]);
                    $result = $this->locked($folderLock, function () use ($id, $record, $task, $targetFolder, $folderLock): array {
                        if ($this->tasks->isFolderBusy($id, $record['user_id'], $targetFolder)) {
                            throw new LockedException($folderLock);
                        }
                        $this->tasks->updateTask($id, ['import_state' => 'importing', 'import_error' => '',
                            'next_attempt' => time() + self::IMPORT_LEASE]);
                        return $this->storage->syncCompletedTask($record['user_id'], $task, $targetFolder,
                            $this->importLease($id, ['task:' . $id, $folderLock]));
                    });
                    if (empty($result['synced'])) {
                        throw new \RuntimeException($result['message'] ?? 'Import failed');
                    }
                    $this->tasks->updateTask($id, ['import_state' => 'imported', 'synced' => true,
                        'destination' => $result['destination'] ?? '', 'import_error' => '', 'retry_count' => 0, 'next_attempt' => 0]);
                } catch (LockedException) {
                    // Another import into the same folder is running. Waiting for it is not a failure.
                    $fields = ['next_attempt' => time() + self::BUSY_FOLDER_DELAY];
                    if ($record['import_state'] === 'importing') {
                        // Left behind by a killed process; a waiting import must not look like a running one.
                        $fields['import_state'] = 'pending';
                    }
                    $this->tasks->updateTask($id, $fields);
                } catch (\Throwable $e) {
                    $attempts = (int)$record['retry_count'] + 1;
                    $exhausted = $attempts >= self::MAX_AUTOMATIC_IMPORT_ATTEMPTS;
                    $message = $this->safeError($e);
                    if ($exhausted) {
                        $message .= ' Automatic retries are paused; use Retry import after fixing the cause.';
                    }
                    $this->tasks->updateTask($id, ['import_state' => 'failed', 'import_error' => $message,
                        'retry_count' => $attempts, 'next_attempt' => $exhausted ? time() + self::PAUSED_RETRY_DELAY
                            : time() + min(3600, 60 * (2 ** min($attempts, 6)))]);
                    $this->logger->warning($exhausted ? 'Download import failed; automatic retries are paused' : 'Download import will be retried',
                        ['app' => 'nddownloader_qbit', 'task' => $id, 'attempt' => $attempts]);
                }
            });
        } catch (LockedException) {
            // A concurrent request/job owns this task. The timed poll will enqueue it again.
        }
    }

    private function finishRemoval(array $record): void {
        if (!$this->removeDownloaderTasks($record, $this->clientFor($record))) {
            $this->tasks->updateTask($record['task_id'], ['next_attempt' => time() + 30]);
            $this->jobs->add(ImportTaskJob::class, ['taskId' => $record['task_id']]);
            return;
        }
        if ($record['delete_files']) {
            $files = json_decode($record['source_manifest'] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
            $this->storage->deleteSourceFiles([
                'id' => $record['task_id'], 'downloader' => $record['downloader'],
                'sourceDir' => $record['source_dir'], 'backendInstance' => $record['backend_instance'], 'files' => $files,
            ]);
        }
        $this->storage->deleteImportLeftovers($record);
        $this->tasks->deleteTask($record['task_id']);
    }

    /**
     * Removes the bound downloader task and the original submission when it differs: the aria2
     * metadata step of a magnet, or a submission that a restarted downloader re-created. Returns
     * false while the downloader still reports one of them.
     */
    private function removeDownloaderTasks(array $record, DownloaderInterface $client, bool &$removalAttempted = false): bool {
        $queue = $record['backend_id'] ? [(string)$record['backend_id']] : [];
        $submission = $record['submission_ref'] ? $client->findSubmission((string)$record['submission_ref']) : null;
        if ($submission !== null && $this->usesAssignedDirectory($record, $submission)) {
            $queue[] = (string)$submission['backendId'];
        }
        $seen = [];
        $removed = true;
        while ($queue !== [] && count($seen) < 32) {
            $id = (string)array_shift($queue);
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $current = $client->fetchTask($id);
            if ($current === null) {
                continue;
            }
            if (!$this->usesAssignedDirectory($record, $current)) {
                throw new TaskException('Downloader task no longer uses its assigned directory');
            }
            // Downloads this one started (an aria2 magnet's payload, possibly just created) go too.
            foreach ($current['followedBy'] ?? [] as $child) {
                $queue[] = (string)$child;
            }
            $removalAttempted = true;
            $client->remove($id);
            if ($client->fetchTask($id) !== null) {
                $removed = false;
            }
        }
        return $removed;
    }

    private function refresh(array &$record): ?array {
        $client = $this->clientFor($record);
        $data = $record['backend_id'] ? $client->fetchTask($record['backend_id']) : null;
        if (!$data && $record['submission_ref']) {
            // Unconfirmed submissions, and tasks a restarted downloader re-created under the submission
            // reference (aria2 restarts a magnet's metadata step), are found through the reference.
            $data = $client->findSubmission($record['submission_ref']);
        }
        if (!$data) {
            $status = $record['backend_id'] ? 'missing' : (time() - (int)$record['created_at'] < 180 ? 'submitting' : 'error');
            $this->tasks->updateTask($record['task_id'], ['task_status' => $status]);
            return null;
        }
        if (!$this->usesAssignedDirectory($record, $data)) {
            throw new TaskException('Downloader task no longer uses its assigned directory');
        }
        // aria2 metadata downloads can spawn a new GID for the actual payload.
        $visited = [];
        for ($depth = 0; !empty($data['followedBy']); $depth++) {
            if ($depth >= 8 || count($data['followedBy']) !== 1) {
                throw new TaskException('Unsupported multi-task download; add a single file or torrent');
            }
            $child = (string)$data['followedBy'][0];
            if (isset($visited[$child])) {
                throw new TaskException('Invalid downloader task chain');
            }
            $visited[$child] = true;
            $data = $client->fetchTask($child);
            if (!$data) {
                return null;
            }
            if (!$this->usesAssignedDirectory($record, $data)) {
                throw new TaskException('Downloader task no longer uses its assigned directory');
            }
        }
        $backendId = (string)$data['backendId'];
        if (!$this->usesAssignedDirectory($record, $data)) {
            throw new TaskException('Downloader task no longer uses its assigned directory');
        }
        if ($backendId !== $record['backend_id']) {
            $this->bindBackend($record, $backendId);
            $record['backend_id'] = $backendId;
        }
        $snapshot = $data;
        unset($snapshot['files'], $snapshot['saveDir'], $snapshot['infoHash']);
        $fields = ['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'task_status' => $data['status'],
            'task_name' => $data['name'] ?? $record['task_name']];
        if (!empty($data['files'])) {
            $fields['source_manifest'] = json_encode($data['files'], JSON_THROW_ON_ERROR);
        }
        $this->tasks->updateTask($record['task_id'], $fields);
        $record = array_replace($record, $fields);
        return $data;
    }

    private function bindBackend(array $record, string $backendId): void {
        $owner = $this->tasks->findByBackend($record['downloader'], $record['backend_instance'], $backendId);
        if ($owner && $owner['task_id'] !== $record['task_id']) {
            throw new TaskException('Downloader task is already assigned');
        }
        $this->tasks->updateTask($record['task_id'], ['backend_id' => $backendId]);
    }

    private function usesAssignedDirectory(array $record, array $task): bool {
        return isset($task['saveDir']) && is_string($task['saveDir'])
            && rtrim($task['saveDir'], '/') === rtrim($record['source_dir'], '/');
    }

    /** True when the task's downloader is disabled, unconfigured or was reconfigured to another instance. */
    private function isDetached(array $record): bool {
        if ($record['downloader'] === 'legacy') {
            return false;
        }
        try {
            $settings = $this->config->getBackend($record['downloader']);
        } catch (\Throwable) {
            return true;
        }
        return !$settings['enabled'] || !$settings['configured'] || $settings['instanceId'] !== $record['backend_instance'];
    }

    private function clientFor(array $record): DownloaderInterface {
        if ($record['downloader'] === 'legacy') {
            throw new TaskException('Legacy ND tasks must be managed in the original download service');
        }
        $settings = $this->config->getBackend($record['downloader']);
        if ($settings['instanceId'] !== $record['backend_instance']) {
            throw new TaskException('Downloader connection changed; this task belongs to the previous instance');
        }
        return $this->downloaders->get($record['downloader']);
    }

    private function owned(string $userId, string $id): array {
        $record = $this->tasks->getTask($id);
        if (!$record || $record['user_id'] !== $userId) {
            throw new TaskException('Task not found', 404);
        }
        return $record;
    }

    private function present(array $record, ?array $data, bool $available = true): array {
        $cached = json_decode($record['snapshot'] ?? '{}', true) ?: [];
        $state = $data ?? $cached;
        $status = $state['status'] ?? $record['task_status'];
        if ($record['downloader'] === 'legacy') {
            $status = 'legacy';
        } elseif (!$available) {
            $status = 'offline';
        } elseif ($data === null) {
            $status = $record['backend_id'] ? 'missing' : $record['task_status'];
        }
        $complete = (bool)($state['downloadComplete'] ?? $record['synced']);
        if (!empty($state['followedBy'])) {
            $status = 'metadata';
            $complete = false;
        }
        $busy = $record['delete_pending'] || $record['import_state'] === 'importing';
        return [
            'id' => $record['task_id'], 'downloader' => $record['downloader'], 'backendId' => $record['backend_id'],
            'name' => $state['name'] ?? $record['task_name'] ?? $record['task_id'], 'status' => $status,
            'downloadComplete' => $complete, 'seeding' => $available && (bool)($state['seeding'] ?? false),
            'importState' => $record['synced'] ? 'imported' : $record['import_state'],
            'importError' => $record['import_error'] ?? '', 'targetFolder' => $record['target_folder'] ?? '',
            'destination' => $record['destination'] ?? '',
            'progress' => max(0.0, min(1.0, (float)($state['progress'] ?? 0))),
            'bytesDone' => (int)($state['bytesDone'] ?? 0), 'bytesTotal' => (int)($state['bytesTotal'] ?? 0),
            'speedBps' => $available ? (int)($state['speedBps'] ?? 0) : 0,
            'uploadSpeedBps' => $available ? (int)($state['uploadSpeedBps'] ?? 0) : 0,
            'etaSec' => $available ? (int)($state['etaSec'] ?? -1) : -1,
            'error' => $status === 'offline' ? 'Downloader unavailable, disabled or connection changed'
                : ($status === 'missing' ? 'Task no longer exists in the downloader' : ($state['error'] ?? '')),
            'backendAvailable' => $available && $record['downloader'] !== 'legacy',
            'canPause' => !$busy && $data !== null && $available && (bool)($data['canPause'] ?? false),
            'canResume' => !$busy && $data !== null && $available && (bool)($data['canResume'] ?? false),
            'canSync' => !$busy && $data !== null && $available && $complete && !$record['synced'],
            'deletePending' => (bool)$record['delete_pending'],
            // Offered when Remove cannot complete: the downloader is unavailable, or a removal attempt failed.
            'canForget' => $record['downloader'] !== 'legacy' && (!$available
                || ((bool)$record['delete_pending'] && ($record['import_error'] ?? '') !== '')),
        ];
    }

    private function validateDestination(string $userId, string $path): void {
        $folder = $this->rootFolder->getUserFolder($userId);
        if ($path === '') {
            return;
        }
        foreach (explode('/', $path) as $segment) {
            if (!$folder->nodeExists($segment)) {
                return;
            }
            $node = $folder->get($segment);
            if (!$node instanceof Folder) {
                throw new InvalidArgumentException('Destination path is not a folder');
            }
            $folder = $node;
        }
    }

    /**
     * Returns a callback that keeps other processes away from a running import, at most once per renewal interval.
     *
     * Locks alone are not enough: Nextcloud drops them after an hour by default, and installing or updating any
     * app changes the prefix of Redis locks, which hides existing locks from new processes.
     */
    private function importLease(string $id, array $lockKeys): \Closure {
        $renewedAt = 0;
        return function () use ($id, $lockKeys, &$renewedAt): void {
            if (time() - $renewedAt < self::LEASE_RENEWAL_INTERVAL) {
                return;
            }
            $renewedAt = time();
            $this->tasks->updateTask($id, ['next_attempt' => $renewedAt + self::IMPORT_LEASE]);
            foreach ($lockKeys as $key) {
                try {
                    // Changing a lock restarts its lifetime. While it is shared, others still cannot lock it exclusively.
                    $this->locks->changeLock($this->lockPath($key), ILockingProvider::LOCK_SHARED);
                    $this->locks->changeLock($this->lockPath($key), ILockingProvider::LOCK_EXCLUSIVE);
                } catch (LockedException) {
                    $this->logger->warning('An import lock expired before it could be renewed', ['app' => 'nddownloader_qbit']);
                }
            }
        };
    }

    /** A running import may hold a lock that is invisible to this process, so its database claim counts too. */
    private function ownedIdle(string $userId, string $id): array {
        $record = $this->owned($userId, $id);
        if ($record['import_state'] === 'importing' && (int)$record['next_attempt'] > time()) {
            throw new LockedException('task:' . $id);
        }
        return $record;
    }

    private function lockPath(string $key): string {
        return hash('sha256', 'nddownloader_qbit/' . $key);
    }

    private function locked(string $key, callable $callback): mixed {
        $path = $this->lockPath($key);
        $this->locks->acquireLock($path, ILockingProvider::LOCK_EXCLUSIVE);
        try {
            return $callback();
        } finally {
            $this->locks->releaseLock($path, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }

    private function safeError(\Throwable $error): string {
        $message = $error->getMessage();
        foreach (DownloaderConfig::IDS as $id) {
            try {
                $backend = $this->config->getBackend($id);
                foreach (['secret', 'password'] as $field) {
                    if ($backend[$field] !== '') {
                        $message = str_replace($backend[$field], '[redacted]', $message);
                    }
                }
            } catch (\Throwable) {
            }
        }
        // Cut on a character boundary so the stored message stays valid UTF-8 for JSON responses.
        return mb_strcut($message, 0, 1000, 'UTF-8');
    }
}
