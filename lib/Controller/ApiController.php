<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Controller;

use InvalidArgumentException;
use OCA\NdDownloaderQbit\Service\DownloaderConfig;
use OCA\NdDownloaderQbit\Service\DownloaderRegistry;
use OCA\NdDownloaderQbit\Service\StorageSyncService;
use OCA\NdDownloaderQbit\Service\TaskException;
use OCA\NdDownloaderQbit\Service\TaskService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

class ApiController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private TaskService $tasks,
        private DownloaderConfig $config,
        private DownloaderRegistry $downloaders,
        private StorageSyncService $storage,
        private IUserSession $userSession,
        private IGroupManager $groupManager,
        private ILockingProvider $locks,
        private LoggerInterface $logger
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    public function getTasks(?string $status = null): DataResponse {
        return $this->respond(function () use ($status): array {
            $tasks = $this->tasks->list($this->userId());
            if ($status !== null && $status !== '' && $status !== 'all') {
                $tasks = array_values(array_filter($tasks, static fn (array $task): bool => $task['status'] === $status));
            }
            return ['tasks' => $tasks];
        });
    }

    #[NoAdminRequired]
    public function getTask(string $taskId): DataResponse {
        return $this->respond(fn (): array => ['task' => $this->tasks->get($this->userId(), $taskId)]);
    }

    #[NoAdminRequired]
    public function getStats(): DataResponse {
        return $this->respond(function (): array {
            $stats = ['totalDownloadSpeed' => 0, 'totalUploadSpeed' => 0, 'activeTasks' => 0, 'waitingTasks' => 0, 'stoppedTasks' => 0];
            foreach ($this->tasks->list($this->userId()) as $task) {
                $stats['totalDownloadSpeed'] += $task['speedBps'];
                $stats['totalUploadSpeed'] += $task['uploadSpeedBps'];
                if (in_array($task['status'], ['downloading', 'metadata', 'checking', 'moving'], true)) {
                    $stats['activeTasks']++;
                } elseif (in_array($task['status'], ['queued', 'submitting'], true)) {
                    $stats['waitingTasks']++;
                } elseif ($task['status'] === 'paused') {
                    $stats['stoppedTasks']++;
                }
            }
            return ['stats' => $stats];
        });
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 10, period: 60)]
    public function addTask(
        string $kind = 'url', ?string $url = null, ?string $magnet = null, ?string $torrent = null,
        ?string $filename = null, ?string $targetFolder = null, ?string $downloader = null
    ): DataResponse {
        return $this->respond(function () use ($kind, $url, $magnet, $torrent, $filename, $targetFolder, $downloader): array {
            $task = $this->tasks->create($this->userId(), compact('kind', 'url', 'magnet', 'torrent', 'filename'), $downloader, $targetFolder ?? '');
            return ['task' => $task, 'targetFolder' => $task['targetFolder']];
        });
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function pauseTask(string $taskId): DataResponse {
        return $this->respond(fn (): array => ['task' => $this->tasks->control($this->userId(), $taskId, 'pause')]);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function resumeTask(string $taskId): DataResponse {
        return $this->respond(fn (): array => ['task' => $this->tasks->control($this->userId(), $taskId, 'resume')]);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function deleteTask(string $taskId, bool $deleteFiles = false): DataResponse {
        return $this->respond(function () use ($taskId, $deleteFiles): array {
            $removed = $this->tasks->remove($this->userId(), $taskId, $deleteFiles);
            return ['removed' => $removed, 'pending' => !$removed];
        });
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function deleteTaskFallback(string $taskId, bool $deleteFiles = false): DataResponse {
        return $this->deleteTask($taskId, $deleteFiles);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function forgetTask(string $taskId): DataResponse {
        return $this->respond(function () use ($taskId): array {
            $this->tasks->forget($this->userId(), $taskId);
            return ['removed' => true, 'pending' => false];
        });
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function syncTask(string $taskId): DataResponse {
        return $this->respond(fn (): array => [
            'queued' => true, 'task' => $this->tasks->queueImport($this->userId(), $taskId),
        ]);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 10, period: 60)]
    public function scanPath(string $targetFolder = ''): DataResponse {
        return $this->respond(fn (): array => ['result' => $this->storage->scanPath(
            $this->userId(), $this->storage->sanitizeTargetFolder($targetFolder)
        )]);
    }

    #[NoAdminRequired]
    public function getSettings(): DataResponse {
        return $this->respond(fn (): array => $this->config->getSettings($this->groupManager->isAdmin($this->userId())));
    }

    public function saveSettings(
        array $downloaders = [], ?string $defaultDownloader = null, ?string $domainAllowlist = null,
        ?string $domainDenylist = null, ?bool $allowPrivateNetwork = null, ?int $maxActiveTasksPerUser = null
    ): DataResponse {
        return $this->respond(function () use ($downloaders, $defaultDownloader, $domainAllowlist, $domainDenylist, $allowPrivateNetwork, $maxActiveTasksPerUser): array {
            $this->requireAdmin();
            $path = hash('sha256', 'nddownloader_qbit/submission');
            $this->locks->acquireLock($path, ILockingProvider::LOCK_EXCLUSIVE);
            try {
                $policies = array_filter(compact('domainAllowlist', 'domainDenylist', 'allowPrivateNetwork', 'maxActiveTasksPerUser'), static fn ($value): bool => $value !== null);
                $this->config->save($downloaders, $defaultDownloader, $policies);
            } finally {
                $this->locks->releaseLock($path, ILockingProvider::LOCK_EXCLUSIVE);
            }
            return $this->config->getSettings(true);
        });
    }

    #[UserRateLimit(limit: 20, period: 60)]
    public function testConnection(?string $downloader = null): DataResponse {
        return $this->respond(function () use ($downloader): array {
            $this->requireAdmin();
            $id = $downloader ?: $this->config->getDefaultDownloader();
            $result = $this->downloaders->get($id)->testConnection();
            $settings = $this->config->getBackend($id);
            $result['downloader'] = $id;
            $result['storageReadable'] = is_dir($settings['localDir']) && is_readable($settings['localDir']);
            return $result;
        });
    }

    public function getStatus(): DataResponse {
        return $this->respond(function (): array {
            $this->requireAdmin();
            return ['status' => $this->config->getSettings(true)['downloaders']];
        });
    }

    private function requireAdmin(): void {
        if (!$this->groupManager->isAdmin($this->userId())) {
            throw new TaskException('Admin privileges required', 403);
        }
    }

    private function userId(): string {
        $user = $this->userSession->getUser();
        if ($user === null) {
            throw new TaskException('User not logged in', 401);
        }
        return $user->getUID();
    }

    private function respond(callable $action): DataResponse {
        try {
            return new DataResponse(array_replace(['success' => true], $action()));
        } catch (TaskException $e) {
            return new DataResponse(['success' => false, 'error' => $e->getMessage()], $e->httpStatus);
        } catch (InvalidArgumentException $e) {
            return new DataResponse(['success' => false, 'error' => $e->getMessage()], 400);
        } catch (LockedException $e) {
            return new DataResponse(['success' => false, 'error' => 'Another operation is in progress; try again shortly'], 409);
        } catch (\Throwable $e) {
            $this->logger->error('Downloader request failed', ['app' => 'nddownloader_qbit', 'exceptionType' => get_class($e)]);
            return new DataResponse(['success' => false, 'error' => 'Downloader operation failed. Check the connection and storage settings.'], 502);
        }
    }
}

