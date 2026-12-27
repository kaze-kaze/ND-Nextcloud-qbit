<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Tests\Unit;

use OCA\NdDownloaderQbit\Downloader\DownloaderInterface;
use OCA\NdDownloaderQbit\Downloader\DownloaderRejectedException;
use OCA\NdDownloaderQbit\Downloader\DuplicateDownloadException;
use OCA\NdDownloaderQbit\Service\DownloaderConfig;
use OCA\NdDownloaderQbit\Service\DownloaderRegistry;
use OCA\NdDownloaderQbit\Service\StorageSyncService;
use OCA\NdDownloaderQbit\Service\TaskException;
use OCA\NdDownloaderQbit\Service\TaskInputService;
use OCA\NdDownloaderQbit\Service\TaskOwnershipService;
use OCA\NdDownloaderQbit\Service\TaskService;
use OCA\NdDownloaderQbit\Service\UrlValidator;
use OCA\NdDownloaderQbit\Tests\Support\TestTempManager;
use OCA\NdDownloaderQbit\Tests\Support\TestRemoteHostValidator;
use OCP\BackgroundJob\IJobList;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;
use RuntimeException;

class TaskServiceTest {
    private const MAGNET = 'magnet:?xt=urn:btih:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa&dn=example';

    private function createFixture(int $taskLimit = 5, string $defaultDownloader = 'aria2'): array {
        $store = new TaskServiceTestMemoryConfig();
        $crypto = new TaskServiceTestCrypto();
        $config = new DownloaderConfig($store, $crypto);
        $config->save([
            'aria2' => [
                'enabled' => true,
                'endpoint' => 'https://aria.example/rpc',
                'secret' => 'aria-secret-cleartext',
            ],
            'qbittorrent' => [
                'enabled' => true,
                'endpoint' => 'https://qbit.example',
                'username' => 'qbit-user',
                'password' => 'qbit-password-cleartext',
            ],
        ], $defaultDownloader, ['maxActiveTasksPerUser' => $taskLimit]);

        $repository = new TaskServiceTestRepository();
        $aria2 = new TaskServiceTestDownloader('aria2');
        $qbittorrent = new TaskServiceTestDownloader('qbittorrent');
        $registry = new TaskServiceTestDownloaderRegistry($config, [
            'aria2' => $aria2,
            'qbittorrent' => $qbittorrent,
        ]);
        $locks = new TaskServiceTestLockingProvider();
        $storage = new TaskServiceTestStorage($locks);
        $jobs = new TaskServiceTestJobList();
        $rootFolder = new class implements IRootFolder {
            public function getUserFolder(string $userId): Folder {
                return new Folder('/users/' . $userId);
            }
        };
        $httpClients = new class implements IClientService {
            public function newClient() {
                throw new RuntimeException('Unexpected HTTP client use in a Magnet test');
            }
        };
        $inputs = new TaskInputService(new UrlValidator($store), $httpClients, new TestTempManager(), new TestRemoteHostValidator());
        $logger = new TaskServiceTestLogger();
        $service = new TaskService($registry, $config, $repository, $storage, $inputs, $rootFolder, $locks, $jobs, $logger);

        return [
            'service' => $service, 'config' => $config, 'store' => $store, 'repository' => $repository,
            'aria2' => $aria2, 'qbittorrent' => $qbittorrent, 'registry' => $registry,
            'storage' => $storage, 'jobs' => $jobs, 'locks' => $locks,
        ];
    }

    private function seedTask(
        array $fixture,
        string $taskId = 'local-task',
        string $userId = 'alice',
        string $downloader = 'aria2',
        string $backendId = 'remote-task',
        array $remoteChanges = [],
        array $recordChanges = []
    ): array {
        $config = $fixture['config'];
        $backend = $config->getBackend($downloader);
        $sourceDir = $backend['downloadDir'] . '/nddownloader_qbit/' . substr(hash('sha256', $userId), 0, 20) . '/' . $taskId;
        $record = array_replace([
            'task_id' => $taskId, 'user_id' => $userId, 'target_folder' => '',
            'created_at' => time() - 600, 'updated_at' => time() - 600, 'synced' => false,
            'downloader' => $downloader, 'backend_id' => $backendId, 'backend_instance' => $backend['instanceId'],
            'source_dir' => $sourceDir, 'submission_ref' => 'reference-' . $taskId,
            'task_name' => 'Example download', 'task_status' => 'downloading', 'import_state' => 'pending',
            'import_error' => '', 'retry_count' => 0, 'next_attempt' => 0, 'delete_pending' => false,
            'delete_files' => false, 'source_manifest' => null, 'snapshot' => '{}', 'destination' => '',
        ], $recordChanges);
        $fixture['repository']->createTask($record);

        $remote = array_replace(
            TaskServiceTestDownloader::taskData($backendId, $record['source_dir']),
            $remoteChanges
        );
        $fixture[$downloader]->putTask($backendId, $remote);

        return $record;
    }

    private function expectTaskException(callable $callback, int $status = 409): TaskException {
        try {
            $callback();
        } catch (TaskException $e) {
            assert($e->httpStatus === $status);
            return $e;
        }

        throw new \Exception('Expected TaskException with HTTP status ' . $status);
    }

    public function testRoutesBothBackendsAndChangingDefaultLeavesExistingTaskPinned(): void {
        $fixture = $this->createFixture();
        $service = $fixture['service'];

        $ariaTask = $service->create('alice', ['kind' => 'magnet', 'magnet' => self::MAGNET]);
        assert($ariaTask['downloader'] === 'aria2');
        assert(count($fixture['aria2']->submissions) === 1);
        assert(count($fixture['qbittorrent']->submissions) === 0);

        $fixture['config']->save([], 'qbittorrent');
        $qbitTask = $service->create('alice', ['kind' => 'magnet', 'magnet' => self::MAGNET]);
        assert($qbitTask['downloader'] === 'qbittorrent');
        assert(count($fixture['qbittorrent']->submissions) === 1);

        $oldTask = $service->get('alice', $ariaTask['id']);
        assert($oldTask['downloader'] === 'aria2');
        assert($oldTask['backendId'] === $ariaTask['backendId']);
        assert($fixture['repository']->getTask($ariaTask['id'])['downloader'] === 'aria2');
        assert($fixture['aria2']->lastSubmitted['input']['kind'] === 'magnet');
        assert($fixture['qbittorrent']->lastSubmitted['input']['kind'] === 'magnet');
    }

    public function testTaskOwnershipFailureIsReportedAsNotFound(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, 'alice-task', 'alice');

        $this->expectTaskException(fn () => $fixture['service']->get('bob', $record['task_id']), 404);
        assert($fixture['aria2']->fetchCalls === []);
    }

    public function testDuplicateTorrentReusesSameUsersTaskAndRejectsAnotherUsersTask(): void {
        $fixture = $this->createFixture();
        $existing = $this->seedTask($fixture, 'existing-task', 'alice', 'aria2', 'aria-existing');
        $fixture['aria2']->duplicateBackendId = 'aria-existing';

        $reused = $fixture['service']->create('alice', ['kind' => 'magnet', 'magnet' => self::MAGNET]);
        assert($reused['id'] === $existing['task_id']);
        assert($reused['backendId'] === 'aria-existing');
        assert($fixture['repository']->getUserTaskIds('alice') === ['existing-task']);

        $this->expectTaskException(fn () => $fixture['service']->create('bob', ['kind' => 'magnet', 'magnet' => self::MAGNET]));
        assert($fixture['repository']->getUserTaskIds('bob') === []);
        assert($fixture['repository']->getUserTaskIds('alice') === ['existing-task']);
    }

    public function testListReportsMissingRemoteTaskWithoutMarkingBackendOffline(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture);
        $fixture['aria2']->forgetTask((string)$record['backend_id']);

        $listed = $fixture['service']->list('alice');
        assert(count($listed) === 1);
        assert($listed[0]['status'] === 'missing');
        assert($listed[0]['backendAvailable'] === true);
        assert($listed[0]['error'] === 'Task no longer exists in the downloader');
    }

    public function testMismatchedRemoteDirectoryIsOfflineInGetAndList(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: ['saveDir' => '/downloads/someone-elses-task']);

        $single = $fixture['service']->get('alice', $record['task_id']);
        $listed = $fixture['service']->list('alice')[0];
        foreach ([$single, $listed] as $task) {
            assert($task['status'] === 'offline');
            assert($task['backendAvailable'] === false);
            assert($task['canPause'] === false);
            assert($task['canResume'] === false);
        }
        assert($fixture['repository']->getTask($record['task_id'])['backend_id'] === $record['backend_id']);
    }

    public function testDirectoryMatchIgnoresOnlyTrailingSlash(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: ['saveDir' => '']);
        $remote = $fixture['aria2']->tasks[$record['backend_id']];
        $remote['saveDir'] = $record['source_dir'] . '///';
        $fixture['aria2']->putTask((string)$record['backend_id'], $remote);

        assert($fixture['service']->get('alice', $record['task_id'])['status'] === 'downloading');

        $remote['saveDir'] = $record['source_dir'] . '-other';
        $fixture['aria2']->putTask((string)$record['backend_id'], $remote);
        assert($fixture['service']->get('alice', $record['task_id'])['status'] === 'offline');
    }

    public function testDisabledBackendAndRestoredEndpointIsolateAndRecoverOldTasks(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture);
        $config = $fixture['config'];
        $original = $config->getBackend('aria2');

        $config->save(['aria2' => ['enabled' => false]]);
        assert($fixture['service']->get('alice', $record['task_id'])['status'] === 'offline');
        assert(count($fixture['aria2']->fetchCalls) === 0);

        $config->save(['aria2' => ['enabled' => true]]);
        assert($fixture['service']->get('alice', $record['task_id'])['status'] === 'downloading');

        $config->save(['aria2' => ['endpoint' => 'https://aria-temporary.example/rpc']]);
        assert($fixture['service']->get('alice', $record['task_id'])['status'] === 'offline');
        assert($fixture['repository']->getTask($record['task_id'])['backend_instance'] === $record['backend_instance']);

        $config->save(['aria2' => ['endpoint' => $original['endpoint']]]);
        assert($config->getBackend('aria2')['instanceId'] === $record['backend_instance']);
        assert($fixture['service']->get('alice', $record['task_id'])['status'] === 'downloading');
    }

    public function testActiveTaskLimitCountsAcrossBackends(): void {
        $fixture = $this->createFixture(taskLimit: 1);
        $this->seedTask($fixture, 'aria-active', 'alice', 'aria2', 'aria-active');

        $error = $this->expectTaskException(
            fn () => $fixture['service']->create('alice', ['kind' => 'magnet', 'magnet' => self::MAGNET], 'qbittorrent'),
            429
        );
        assert(str_contains($error->getMessage(), 'Active download limit reached'));
        assert($fixture['qbittorrent']->submissions === []);
        assert($fixture['repository']->getUserTaskIds('alice') === ['aria-active']);
    }

    public function testImportFailureIsRedactedRetriedAndImportedTasksAreIdempotent(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: [
            'status' => 'completed',
            'downloadComplete' => true,
            'files' => [['path' => '/downloads/example.bin', 'relativePath' => 'example.bin', 'size' => 12]],
        ]);
        $fixture['storage']->syncException = new RuntimeException('Import failed with aria-secret-cleartext');

        $before = time();
        $fixture['service']->process($record['task_id']);
        $afterFailure = $fixture['repository']->getTask($record['task_id']);
        assert($afterFailure['import_state'] === 'failed');
        assert($afterFailure['retry_count'] === 1);
        assert($afterFailure['next_attempt'] >= $before + 120);
        assert($afterFailure['next_attempt'] <= $before + 123);
        assert(str_contains($afterFailure['import_error'], '[redacted]'));
        assert(!str_contains($afterFailure['import_error'], 'aria-secret-cleartext'));
        assert(count($fixture['storage']->syncCalls) === 1);

        $fixture['repository']->updateTask($record['task_id'], ['next_attempt' => 0]);
        $fixture['storage']->syncException = null;
        $fixture['service']->process($record['task_id']);
        $imported = $fixture['repository']->getTask($record['task_id']);
        assert($imported['import_state'] === 'imported');
        assert($imported['synced'] === true);
        assert($imported['retry_count'] === 0);
        assert($imported['destination'] === 'Downloads/Example download');
        assert(count($fixture['storage']->syncCalls) === 2);

        $queuedBefore = count($fixture['jobs']->jobs);
        $fixture['service']->queueImport('alice', $record['task_id']);
        $fixture['service']->process($record['task_id']);
        assert(count($fixture['jobs']->jobs) === $queuedBefore);
        assert(count($fixture['storage']->syncCalls) === 2);
    }

    public function testImportsUseExclusiveLockScopedToUserAndTargetFolder(): void {
        $fixture = $this->createFixture();
        $target = hash('sha256', 'nddownloader_qbit/destination:alice:Movies');
        $otherTarget = hash('sha256', 'nddownloader_qbit/destination:alice:Pictures');
        $otherUser = hash('sha256', 'nddownloader_qbit/destination:bob:Movies');

        $this->seedTask($fixture, 'alice-movie-1', 'alice', 'aria2', 'remote-movie-1', [
            'status' => 'completed', 'downloadComplete' => true,
        ], ['target_folder' => 'Movies']);
        $this->seedTask($fixture, 'alice-movie-2', 'alice', 'aria2', 'remote-movie-2', [
            'status' => 'completed', 'downloadComplete' => true,
        ], ['target_folder' => 'Movies']);
        $this->seedTask($fixture, 'alice-pictures', 'alice', 'aria2', 'remote-pictures', [
            'status' => 'completed', 'downloadComplete' => true,
        ], ['target_folder' => 'Pictures']);
        $this->seedTask($fixture, 'bob-movies', 'bob', 'aria2', 'remote-bob-movie', [
            'status' => 'completed', 'downloadComplete' => true,
        ], ['target_folder' => 'Movies']);

        foreach (['alice-movie-1', 'alice-movie-2', 'alice-pictures', 'bob-movies'] as $id) {
            $fixture['service']->process($id);
        }

        assert(in_array($target, $fixture['locks']->acquiredPaths, true));
        assert(in_array($otherTarget, $fixture['locks']->acquiredPaths, true));
        assert(in_array($otherUser, $fixture['locks']->acquiredPaths, true));
        assert(count(array_filter($fixture['storage']->locksDuringSync, static fn (array $held): bool => in_array($target, $held, true))) === 2);
        assert(count($fixture['storage']->syncCalls) === 4);
        assert($fixture['locks']->held === []);
    }

    public function testRemovalWaitsForBackendConfirmationAndPreservesNextcloudFilesByDefault(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: [
            'files' => [['path' => '/downloads/nddownloader_qbit/source/example.bin', 'relativePath' => 'example.bin', 'size' => 4]],
        ], recordChanges: ['target_folder' => 'Movies']);
        $fixture['aria2']->keepAfterRemove = true;
        $fixture['storage']->nextcloudFiles['alice/Movies/example.bin'] = 'already imported';

        $fixture['service']->remove('alice', $record['task_id'], false);
        $pending = $fixture['repository']->getTask($record['task_id']);
        assert($pending['delete_pending'] === true);
        assert($pending['delete_files'] === false);
        assert(isset($fixture['aria2']->tasks[$record['backend_id']]));
        assert($fixture['storage']->deletedSources === []);
        assert($fixture['storage']->nextcloudFiles['alice/Movies/example.bin'] === 'already imported');

        $fixture['aria2']->keepAfterRemove = false;
        $fixture['repository']->updateTask($record['task_id'], ['next_attempt' => 0]);
        $fixture['service']->process($record['task_id']);
        assert($fixture['repository']->getTask($record['task_id']) === null);
        assert(!isset($fixture['aria2']->tasks[$record['backend_id']]));
        assert($fixture['storage']->deletedSources === []);
        assert($fixture['storage']->nextcloudFiles['alice/Movies/example.bin'] === 'already imported');
    }

    public function testFailedRemovalResetsImportBackoffAndQueuesAnIndependentRetry(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, recordChanges: [
            'import_state' => 'failed', 'retry_count' => 8, 'next_attempt' => time() + 3600,
        ]);
        $fixture['aria2']->removeException = new RuntimeException('Temporary removal failure');

        assert($fixture['service']->remove('alice', $record['task_id'], false) === false);
        $pending = $fixture['repository']->getTask($record['task_id']);
        assert($pending['delete_pending'] === true);
        assert($pending['retry_count'] === 0);
        assert($pending['next_attempt'] === 0);
        assert($pending['import_error'] === 'Temporary removal failure');
        assert(end($fixture['jobs']->jobs)['arguments'] === ['taskId' => $record['task_id']]);
        assert($fixture['storage']->deletedSources === []);

        $before = time();
        $fixture['service']->process($record['task_id']);
        $retried = $fixture['repository']->getTask($record['task_id']);
        assert(count($fixture['aria2']->removeCalls) === 2);
        assert($retried['retry_count'] === 1);
        assert($retried['next_attempt'] >= $before + 120);
        assert($retried['next_attempt'] <= time() + 120);
        assert($fixture['storage']->syncCalls === []);

        $fixture['aria2']->removeException = null;
        $fixture['repository']->updateTask($record['task_id'], ['next_attempt' => 0]);
        $fixture['service']->process($record['task_id']);
        assert($fixture['repository']->getTask($record['task_id']) === null);
        assert($fixture['storage']->deletedSources === []);
    }

    public function testSourceFilesAreDeletedOnlyAfterBackendRemovalIsConfirmed(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: [
            'files' => [['path' => '/downloads/nddownloader_qbit/source/example.bin', 'relativePath' => 'example.bin', 'size' => 4]],
        ]);
        $fixture['aria2']->keepAfterRemove = true;

        $fixture['service']->remove('alice', $record['task_id'], true);
        assert($fixture['repository']->getTask($record['task_id'])['delete_pending'] === true);
        assert($fixture['storage']->deletedSources === []);

        $fixture['aria2']->keepAfterRemove = false;
        $fixture['repository']->updateTask($record['task_id'], ['next_attempt' => 0]);
        $fixture['service']->process($record['task_id']);

        assert($fixture['repository']->getTask($record['task_id']) === null);
        assert(count($fixture['storage']->deletedSources) === 1);
        assert($fixture['storage']->deletedSources[0]['files'][0]['relativePath'] === 'example.bin');
        assert($fixture['storage']->leftoverCleanups === [$record['task_id']]);
    }

    public function testDeleteFilesIsRejectedWhenNoSourceManifestExists(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: ['files' => []], recordChanges: ['source_manifest' => null]);

        $this->expectTaskException(fn () => $fixture['service']->remove('alice', $record['task_id'], true));

        assert($fixture['repository']->getTask($record['task_id'])['delete_pending'] === false);
        assert($fixture['aria2']->removeCalls === []);
        assert($fixture['storage']->deletedSources === []);
    }

    public function testMismatchedRootDirectoryIsRejectedBeforeFollowingChildrenOrBinding(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, 'metadata-root-task', remoteChanges: [
            'saveDir' => '/downloads/foreign-root',
            'followedBy' => ['foreign-child'],
        ]);
        $fixture['aria2']->putTask('foreign-child', TaskServiceTestDownloader::taskData(
            'foreign-child',
            $record['source_dir'],
            ['status' => 'downloading', 'canPause' => true]
        ));

        $this->expectTaskException(fn () => $fixture['service']->control('alice', $record['task_id'], 'pause'));

        assert(!in_array('foreign-child', $fixture['aria2']->fetchCalls, true));
        assert($fixture['repository']->getTask($record['task_id'])['backend_id'] === $record['backend_id']);
        assert($fixture['aria2']->pauseCalls === []);
    }

    public function testMismatchedChildDirectoryStopsTraversalBeforeBindingOrControl(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, 'metadata-task', remoteChanges: [
            'followedBy' => ['wrong-directory-child'],
        ]);
        $fixture['aria2']->putTask('wrong-directory-child', TaskServiceTestDownloader::taskData(
            'wrong-directory-child',
            '/downloads/another-task',
            ['followedBy' => ['grandchild'], 'canPause' => true]
        ));
        $fixture['aria2']->putTask('grandchild', TaskServiceTestDownloader::taskData(
            'grandchild',
            $record['source_dir'],
            ['canPause' => true]
        ));

        $this->expectTaskException(fn () => $fixture['service']->control('alice', $record['task_id'], 'pause'));

        assert(in_array('wrong-directory-child', $fixture['aria2']->fetchCalls, true));
        assert(!in_array('grandchild', $fixture['aria2']->fetchCalls, true));
        assert($fixture['repository']->getTask($record['task_id'])['backend_id'] === $record['backend_id']);
        assert($fixture['aria2']->pauseCalls === []);
    }

    public function testMismatchedDirectoryCannotTriggerBackendOrSourceFileRemoval(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: [
            'saveDir' => '/downloads/foreign-task',
            'files' => [['path' => '/downloads/foreign-task/example.bin', 'relativePath' => 'example.bin', 'size' => 4]],
        ]);

        $this->expectTaskException(fn () => $fixture['service']->remove('alice', $record['task_id'], true));

        assert($fixture['repository']->getTask($record['task_id'])['delete_pending'] === false);
        assert($fixture['aria2']->removeCalls === []);
        assert($fixture['storage']->deletedSources === []);
    }

    public function testSubmissionIsNotBoundWhenReturnedTaskUsesAnotherDirectory(): void {
        $fixture = $this->createFixture();
        $fixture['aria2']->submitSaveDir = '/downloads/another-users-task';

        try {
            $fixture['service']->create('alice', ['kind' => 'magnet', 'magnet' => self::MAGNET]);
        } catch (TaskException) {
            // A rejected remote task may leave a pending local record for reconciliation.
        }

        $remoteId = $fixture['aria2']->lastSubmittedBackendId;
        assert($remoteId !== null);
        foreach ($fixture['repository']->getUserTasks('alice') as $record) {
            assert($record['backend_id'] !== $remoteId);
        }
    }

    public function testRejectedSubmissionRemovesLocalRecordAndReportsReason(): void {
        $fixture = $this->createFixture();
        $fixture['aria2']->submitException = new DownloaderRejectedException('aria2 authentication failed');
        $jobsBefore = count($fixture['jobs']->jobs);

        $error = $this->expectTaskException(
            fn () => $fixture['service']->create('alice', ['kind' => 'magnet', 'magnet' => self::MAGNET]),
            502
        );

        assert($error->getMessage() === 'aria2 authentication failed');
        assert($fixture['repository']->getUserTasks('alice') === []);
        assert(count($fixture['jobs']->jobs) === $jobsBefore);
    }

    public function testAmbiguousSubmissionFailureKeepsRecordForReconciliation(): void {
        $fixture = $this->createFixture();
        $fixture['aria2']->submitException = new RuntimeException('Connection reset after the request was sent');

        $task = $fixture['service']->create('alice', ['kind' => 'magnet', 'magnet' => self::MAGNET]);

        $records = $fixture['repository']->getUserTasks('alice');
        assert(count($records) === 1);
        assert($records[0]['task_id'] === $task['id']);
        assert(str_contains($records[0]['import_error'], 'Submission not confirmed'));
        assert(end($fixture['jobs']->jobs)['arguments'] === ['taskId' => $task['id']]);
    }

    public function testDetachedDownloaderTasksDoNotCountTowardsTheLimit(): void {
        $fixture = $this->createFixture(taskLimit: 1);
        $this->seedTask($fixture, 'aria-stuck', 'alice', 'aria2', 'aria-stuck');
        $fixture['config']->save(['aria2' => ['endpoint' => 'https://aria-moved.example/rpc']]);

        $created = $fixture['service']->create('alice', ['kind' => 'magnet', 'magnet' => self::MAGNET], 'qbittorrent');
        assert($created['downloader'] === 'qbittorrent');

        // A task of a temporarily unreachable downloader still counts.
        $limited = $this->createFixture(taskLimit: 1);
        $this->seedTask($limited, 'aria-offline', 'alice', 'aria2', 'aria-offline');
        $limited['aria2']->fetchException = new RuntimeException('Connection refused');
        $this->expectTaskException(
            fn () => $limited['service']->create('alice', ['kind' => 'magnet', 'magnet' => self::MAGNET], 'qbittorrent'),
            429
        );
    }

    public function testRemovalOfDetachedTaskPointsToForgetWhichLeavesDownloaderUntouched(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: [
            'files' => [['path' => '/downloads/nddownloader_qbit/source/example.bin', 'relativePath' => 'example.bin', 'size' => 4]],
        ]);
        $fixture['config']->save(['aria2' => ['enabled' => false]]);

        $error = $this->expectTaskException(fn () => $fixture['service']->remove('alice', $record['task_id'], false));
        assert(str_contains($error->getMessage(), 'Forget'));
        assert($fixture['repository']->getTask($record['task_id'])['delete_pending'] === false);
        $listed = $fixture['service']->list('alice')[0];
        assert($listed['status'] === 'offline' && $listed['canForget'] === true);

        $fixture['service']->forget('alice', $record['task_id']);
        assert($fixture['repository']->getTask($record['task_id']) === null);
        assert($fixture['aria2']->removeCalls === []);
        assert($fixture['storage']->deletedSources === []);
        assert($fixture['storage']->leftoverCleanups === [$record['task_id']]);
    }

    public function testForgetIsRejectedWhileTheDownloaderStillManagesTheTask(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture);

        assert($fixture['service']->get('alice', $record['task_id'])['canForget'] === false);
        $this->expectTaskException(fn () => $fixture['service']->forget('alice', $record['task_id']));
        $this->expectTaskException(fn () => $fixture['service']->forget('bob', $record['task_id']), 404);
        assert($fixture['repository']->getTask($record['task_id']) !== null);
    }

    public function testStuckRemovalCanBeForgotten(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, recordChanges: [
            'delete_pending' => true, 'delete_files' => true,
            'import_error' => 'Source cleanup failed; some listed files may remain',
        ]);

        assert($fixture['service']->get('alice', $record['task_id'])['canForget'] === true);
        $fixture['service']->forget('alice', $record['task_id']);
        assert($fixture['repository']->getTask($record['task_id']) === null);
        // The reachable downloader task is stopped so no ownerless download keeps running.
        assert($fixture['aria2']->removeCalls === [$record['backend_id']]);
        assert($fixture['storage']->deletedSources === []);
    }

    public function testPendingRemovalWithoutFailureIsNotOfferedForForget(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, recordChanges: ['delete_pending' => true, 'import_error' => '']);

        assert($fixture['service']->get('alice', $record['task_id'])['canForget'] === false);
    }

    public function testForgetStillStopsTheBoundTaskWhenListingFails(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture);
        $fixture['aria2']->fetchException = new RuntimeException('Downloader response exceeded the 5 MiB limit');

        $fixture['service']->forget('alice', $record['task_id']);

        assert($fixture['repository']->getTask($record['task_id']) === null);
        assert($fixture['aria2']->removeCalls === [$record['backend_id']]);
    }

    public function testForgetKeepsTheRecordWhenRemovalIsRejected(): void {
        foreach (['aria2', 'qbittorrent'] as $downloader) {
            $fixture = $this->createFixture();
            $record = $this->seedTask($fixture, downloader: $downloader, recordChanges: ['delete_pending' => true]);
            $fixture[$downloader]->removeException = new RuntimeException('Removal rejected');

            $this->expectTaskException(fn () => $fixture['service']->forget('alice', $record['task_id']));

            assert($fixture['repository']->getTask($record['task_id']) !== null);
            assert(isset($fixture[$downloader]->tasks[$record['backend_id']]));
            assert($fixture['storage']->leftoverCleanups === []);
            assert($fixture['storage']->deletedSources === []);
        }
    }

    public function testForgetFallbackWaitsForConfirmedRemoval(): void {
        foreach (['aria2', 'qbittorrent'] as $downloader) {
            $fixture = $this->createFixture();
            $record = $this->seedTask($fixture, downloader: $downloader);
            $fixture[$downloader]->fetchException = new RuntimeException('Downloader response exceeded the 5 MiB limit');
            $fixture[$downloader]->keepAfterRemove = true;

            $this->expectTaskException(fn () => $fixture['service']->forget('alice', $record['task_id']));

            assert($fixture['repository']->getTask($record['task_id']) !== null);
            assert($fixture['storage']->leftoverCleanups === []);
            $fixture[$downloader]->keepAfterRemove = false;
            $fixture['service']->forget('alice', $record['task_id']);
            assert($fixture['repository']->getTask($record['task_id']) === null);
            assert(!isset($fixture[$downloader]->tasks[$record['backend_id']]));
            assert($fixture['storage']->deletedSources === []);
        }
    }

    public function testForgetKeepsTheRecordWhenRemovalConfirmationFails(): void {
        foreach ([false, true] as $listingFails) {
            $fixture = $this->createFixture();
            $record = $this->seedTask($fixture, recordChanges: ['delete_pending' => true]);
            $fixture['aria2']->fetchException = $listingFails ? new RuntimeException('File listing failed') : null;
            $fixture['aria2']->failLookupAfterRemove = true;

            $this->expectTaskException(fn () => $fixture['service']->forget('alice', $record['task_id']));

            assert($fixture['repository']->getTask($record['task_id']) !== null);
            assert($fixture['storage']->leftoverCleanups === []);
            $fixture['aria2']->failLookupAfterRemove = false;
            $fixture['service']->forget('alice', $record['task_id']);
            assert($fixture['repository']->getTask($record['task_id']) === null);
        }
    }

    public function testForgetStillWorksWhenTheDownloaderIsUnreachableBeforeRemoval(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture);
        $fixture['aria2']->fetchException = new RuntimeException('Connection refused');
        $fixture['aria2']->saveDirException = new RuntimeException('Connection refused');

        $fixture['service']->forget('alice', $record['task_id']);

        assert($fixture['repository']->getTask($record['task_id']) === null);
        assert($fixture['aria2']->removeCalls === []);
        assert($fixture['storage']->deletedSources === []);
    }

    public function testRemovalAlsoRemovesTheOriginalSubmissionChain(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, 'magnet-task', backendId: 'payload-gid');
        // aria2 keeps the finished metadata step of a magnet under the submission reference.
        $parent = TaskServiceTestDownloader::taskData('metadata-gid', $record['source_dir'], [
            'status' => 'completed', 'followedBy' => ['payload-gid'],
        ]);
        $fixture['aria2']->putTask('metadata-gid', $parent);
        $fixture['aria2']->submissions[$record['submission_ref']] = $parent;

        assert($fixture['service']->remove('alice', $record['task_id'], false) === true);

        assert($fixture['repository']->getTask($record['task_id']) === null);
        assert($fixture['aria2']->removeCalls === ['payload-gid', 'metadata-gid']);
    }

    public function testRestartedSubmissionIsReboundToItsNewTask(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, 'restarted-task', backendId: 'old-payload');
        $fixture['aria2']->forgetTask('old-payload');
        // After a restart aria2 re-creates the magnet under the submission reference with a new payload.
        $fixture['aria2']->putTask('new-payload', TaskServiceTestDownloader::taskData('new-payload', $record['source_dir']));
        $fixture['aria2']->submissions[$record['submission_ref']] = TaskServiceTestDownloader::taskData(
            'metadata-again', $record['source_dir'], ['followedBy' => ['new-payload']]
        );

        $fixture['service']->process($record['task_id']);

        $rebound = $fixture['repository']->getTask($record['task_id']);
        assert($rebound['backend_id'] === 'new-payload');
        assert($fixture['service']->get('alice', $record['task_id'])['status'] === 'downloading');
    }

    public function testForgetFallbackLeavesATaskInAnotherDirectoryAlone(): void {
        $fixture = $this->createFixture();
        // The hash now belongs to a download in someone else's directory (for example re-added by Bob).
        $record = $this->seedTask($fixture, remoteChanges: ['saveDir' => '/downloads/nddownloader_qbit/bob/other-task']);
        $fixture['aria2']->fetchException = new RuntimeException('Downloader response exceeded the 5 MiB limit');

        $fixture['service']->forget('alice', $record['task_id']);

        assert($fixture['repository']->getTask($record['task_id']) === null);
        assert($fixture['aria2']->removeCalls === []);
    }

    public function testForgetLeavesATaskMovedToAnotherDirectoryAlone(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: ['saveDir' => '/downloads/moved-by-admin']);

        $fixture['service']->forget('alice', $record['task_id']);

        assert($fixture['repository']->getTask($record['task_id']) === null);
        assert($fixture['aria2']->removeCalls === []);
    }

    public function testForgetWaitsWhileTheDownloaderIsStillStopping(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, recordChanges: ['delete_pending' => true, 'import_error' => 'Temporary removal failure']);
        $fixture['aria2']->keepAfterRemove = true;

        $error = $this->expectTaskException(fn () => $fixture['service']->forget('alice', $record['task_id']));

        assert(str_contains($error->getMessage(), 'still stopping'));
        assert($fixture['repository']->getTask($record['task_id']) !== null);
    }

    public function testPendingRemovalNeverRemovesATaskOutsideItsDirectory(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: ['saveDir' => '/downloads/moved-by-admin'],
            recordChanges: ['delete_pending' => true, 'delete_files' => true]);

        $fixture['service']->process($record['task_id']);

        $pending = $fixture['repository']->getTask($record['task_id']);
        assert($pending !== null && str_contains($pending['import_error'], 'assigned directory'));
        assert($fixture['aria2']->removeCalls === []);
        assert($fixture['storage']->deletedSources === []);
    }

    public function testSubmissionInAnotherDirectoryIsNotRemovedWithTheTask(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture);
        $foreign = TaskServiceTestDownloader::taskData('foreign-gid', '/downloads/nddownloader_qbit/bob/other-task');
        $fixture['aria2']->putTask('foreign-gid', $foreign);
        $fixture['aria2']->submissions[$record['submission_ref']] = $foreign;

        assert($fixture['service']->remove('alice', $record['task_id'], false) === true);

        assert($fixture['aria2']->removeCalls === [$record['backend_id']]);
        assert(isset($fixture['aria2']->tasks['foreign-gid']));
    }

    public function testMagnetPayloadStartedDuringRemovalIsRemovedToo(): void {
        $fixture = $this->createFixture();
        // Bound to the metadata step; its payload appears between listing and removal.
        $record = $this->seedTask($fixture, 'racing-task', backendId: 'meta-gid',
            remoteChanges: ['followedBy' => ['payload-gid'], 'status' => 'completed']);
        $fixture['aria2']->putTask('payload-gid', TaskServiceTestDownloader::taskData('payload-gid', $record['source_dir']));
        $fixture['repository']->updateTask($record['task_id'], ['delete_pending' => true]);

        $fixture['service']->process($record['task_id']);

        assert($fixture['repository']->getTask($record['task_id']) === null);
        assert($fixture['aria2']->removeCalls === ['meta-gid', 'payload-gid']);
    }

    public function testRefreshFallbackNeverBindsAnotherRecordsTask(): void {
        $fixture = $this->createFixture();
        $this->seedTask($fixture, 'bob-task', 'bob', 'aria2', 'shared-gid');
        $record = $this->seedTask($fixture, 'alice-task', 'alice', 'aria2', 'alice-old');
        $fixture['aria2']->forgetTask('alice-old');
        $fixture['aria2']->submissions[$record['submission_ref']] = TaskServiceTestDownloader::taskData('shared-gid', $record['source_dir']);

        $fixture['service']->process($record['task_id']);

        $after = $fixture['repository']->getTask($record['task_id']);
        assert($after['backend_id'] === 'alice-old');
        assert(str_contains($after['import_error'], 'already assigned'));
        assert($fixture['repository']->getTask('bob-task')['backend_id'] === 'shared-gid');
    }

    public function testDetachedDownloaderIsRecheckedHourly(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture);
        $fixture['config']->save(['aria2' => ['enabled' => false]]);

        $before = time();
        $fixture['service']->process($record['task_id']);

        $after = $fixture['repository']->getTask($record['task_id']);
        assert($after['next_attempt'] >= $before + 3600 && $after['next_attempt'] <= time() + 3600);
        assert($after['retry_count'] === 0);
    }

    public function testDownloaderErrorIsClearedOnceTheTaskIsReachableAgain(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, recordChanges: [
            'import_state' => 'failed', 'retry_count' => 0,
            'import_error' => 'Downloader task no longer uses its assigned directory',
        ]);

        $fixture['service']->process($record['task_id']);

        $after = $fixture['repository']->getTask($record['task_id']);
        assert($after['import_state'] === 'pending');
        assert($after['import_error'] === '');
    }

    public function testInvalidUtf8FileNameIsRejected(): void {
        $fixture = $this->createFixture();
        try {
            $fixture['service']->create('alice', ['kind' => 'magnet', 'magnet' => self::MAGNET, 'filename' => "bad\xC3"]);
            throw new \Exception('Expected an invalid UTF-8 file name to be rejected');
        } catch (\InvalidArgumentException $e) {
            assert($e->getMessage() === 'Invalid file name');
        }
        assert($fixture['repository']->getUserTasks('alice') === []);
    }

    public function testImportRetriesPauseAfterTheAutomaticBudgetUntilManualRetry(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: [
            'status' => 'completed', 'downloadComplete' => true,
            'files' => [['path' => '/downloads/example.bin', 'relativePath' => 'example.bin', 'size' => 12]],
        ], recordChanges: ['retry_count' => TaskService::MAX_AUTOMATIC_IMPORT_ATTEMPTS - 1, 'import_state' => 'failed']);
        $fixture['storage']->syncException = new RuntimeException('Storage is read-only');

        $fixture['service']->process($record['task_id']);
        $paused = $fixture['repository']->getTask($record['task_id']);
        assert($paused['import_state'] === 'failed');
        assert($paused['retry_count'] === TaskService::MAX_AUTOMATIC_IMPORT_ATTEMPTS);
        assert($paused['next_attempt'] > time() + 365 * 86400);
        assert(str_contains($paused['import_error'], 'Automatic retries are paused'));
        assert(!in_array($record['task_id'], array_column($fixture['repository']->getPendingTasks(), 'task_id'), true));

        $fixture['storage']->syncException = null;
        $fixture['service']->queueImport('alice', $record['task_id']);
        $fixture['service']->process($record['task_id']);
        $imported = $fixture['repository']->getTask($record['task_id']);
        assert($imported['import_state'] === 'imported');
        assert($imported['retry_count'] === 0);
    }

    public function testUnreachableDownloaderDoesNotConsumeImportRetries(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, recordChanges: ['retry_count' => 3]);
        $fixture['aria2']->fetchException = new RuntimeException('cURL error 7: Failed to connect to aria2 port 6800');

        $before = time();
        $fixture['service']->process($record['task_id']);
        $after = $fixture['repository']->getTask($record['task_id']);
        assert($after['retry_count'] === 3);
        assert($after['import_state'] === 'pending');
        assert($after['import_error'] === '', 'Transport details must not be shown to users');
        assert($after['next_attempt'] >= $before + 300 && $after['next_attempt'] <= time() + 300);
        assert($fixture['storage']->syncCalls === []);
    }

    public function testImportIntoABusyFolderWaitsInsteadOfFailing(): void {
        foreach ([['pending', '', 0], ['failed', 'Earlier storage error', 2]] as [$state, $error, $retries]) {
            $fixture = $this->createFixture();
            $record = $this->seedTask($fixture, remoteChanges: ['status' => 'completed', 'downloadComplete' => true],
                recordChanges: ['target_folder' => 'Movies', 'import_state' => $state, 'import_error' => $error, 'retry_count' => $retries]);
            $folderLock = hash('sha256', 'nddownloader_qbit/destination:alice:Movies');
            $fixture['locks']->heldElsewhere = [$folderLock];

            $before = time();
            $fixture['service']->process($record['task_id']);
            $waiting = $fixture['repository']->getTask($record['task_id']);
            assert($waiting['import_state'] === $state, 'Waiting for another import is not a failure');
            assert($waiting['import_error'] === $error);
            assert($waiting['retry_count'] === $retries);
            assert($waiting['next_attempt'] >= $before + 60 && $waiting['next_attempt'] <= time() + 60);
            assert($fixture['storage']->syncCalls === []);
            assert($fixture['locks']->held === []);

            $fixture['locks']->heldElsewhere = [];
            $fixture['repository']->updateTask($record['task_id'], ['next_attempt' => 0]);
            $fixture['service']->process($record['task_id']);
            assert($fixture['repository']->getTask($record['task_id'])['import_state'] === 'imported');
        }
    }

    public function testLongImportsRenewTheirLocksWithoutReleasingThem(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: ['status' => 'completed', 'downloadComplete' => true],
            recordChanges: ['target_folder' => 'Movies']);
        $taskLock = hash('sha256', 'nddownloader_qbit/task:' . $record['task_id']);
        $folderLock = hash('sha256', 'nddownloader_qbit/destination:alice:Movies');
        $fixture['storage']->progressReports = 1;

        $fixture['service']->process($record['task_id']);
        foreach ([$taskLock, $folderLock] as $path) {
            $changes = array_values(array_filter($fixture['locks']->changes, static fn (array $change): bool => $change[0] === $path));
            assert(array_column($changes, 1) === [ILockingProvider::LOCK_SHARED, ILockingProvider::LOCK_EXCLUSIVE],
                'A lock is renewed by changing it to shared and back');
        }
        assert($fixture['locks']->held === []);
        assert($fixture['repository']->getTask($record['task_id'])['import_state'] === 'imported');
    }

    /** Installing or updating any app changes the prefix of Nextcloud's Redis locks and hides existing ones. */
    public function testRunningImportIsNotStartedAgainWhenItsLocksAreInvisible(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: ['status' => 'completed', 'downloadComplete' => true]);
        $fixture['storage']->progressReports = 1;
        $polled = null;
        $fixture['storage']->duringSync = static function () use ($fixture, $record, &$polled): void {
            $fixture['storage']->duringSync = null;
            $fixture['locks']->hideHeldLocks();
            $polled = array_column($fixture['repository']->getPendingTasks(), 'task_id');
            $fixture['service']->process($record['task_id']);
        };
        $fixture['service']->process($record['task_id']);
        assert($polled === [], 'A running import must not be queued again');
        assert(count($fixture['storage']->syncCalls) === 1, 'A running import must not be started twice');
        $done = $fixture['repository']->getTask($record['task_id']);
        assert($done['import_state'] === 'imported' && $done['next_attempt'] === 0);
    }

    public function testUserActionsDoNotDisturbARunningImportWhoseLocksAreInvisible(): void {
        $actions = [
            'import' => static fn (TaskService $service, string $id): mixed => $service->queueImport('alice', $id),
            'remove' => static fn (TaskService $service, string $id): mixed => $service->remove('alice', $id, false),
            'forget' => static fn (TaskService $service, string $id): mixed => $service->forget('alice', $id),
            'pause' => static fn (TaskService $service, string $id): mixed => $service->control('alice', $id, 'pause'),
        ];
        foreach ($actions as $name => $action) {
            $fixture = $this->createFixture();
            $record = $this->seedTask($fixture, remoteChanges: ['status' => 'completed', 'downloadComplete' => true]);
            $refused = false;
            $fixture['storage']->duringSync = static function () use ($fixture, $record, $action, &$refused): void {
                $fixture['storage']->duringSync = null;
                $fixture['locks']->hideHeldLocks();
                try {
                    $action($fixture['service'], $record['task_id']);
                } catch (LockedException) {
                    $refused = true;
                }
                $fixture['service']->process($record['task_id']);
            };
            $fixture['service']->process($record['task_id']);
            assert($refused, 'A running import must be left alone: ' . $name);
            assert(count($fixture['storage']->syncCalls) === 1, 'The import must not be started twice: ' . $name);
            assert($fixture['repository']->getTask($record['task_id'])['import_state'] === 'imported');
        }
    }

    public function testImportsIntoTheSameFolderWaitEvenWhenLocksAreInvisible(): void {
        $fixture = $this->createFixture();
        $complete = ['status' => 'completed', 'downloadComplete' => true];
        foreach (['running' => 'Movies', 'waiting' => 'Movies', 'elsewhere' => 'Music'] as $id => $folder) {
            $this->seedTask($fixture, $id, backendId: 'remote-' . $id, remoteChanges: $complete, recordChanges: ['target_folder' => $folder]);
        }
        $states = [];
        $fixture['storage']->duringSync = static function () use ($fixture, &$states): void {
            $fixture['storage']->duringSync = null;
            $fixture['locks']->hideHeldLocks();
            foreach (['waiting', 'elsewhere'] as $id) {
                $fixture['service']->process($id);
                $states[$id] = $fixture['repository']->getTask($id)['import_state'];
            }
        };
        $fixture['service']->process('running');
        assert($states === ['waiting' => 'pending', 'elsewhere' => 'imported']);
        assert($fixture['repository']->getTask('waiting')['retry_count'] === 0);

        $fixture['repository']->updateTask('waiting', ['next_attempt' => 0]);
        $fixture['service']->process('waiting');
        assert($fixture['repository']->getTask('waiting')['import_state'] === 'imported');
    }

    public function testWaitingImportOfAKilledProcessDoesNotLookLikeARunningOne(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: ['status' => 'completed', 'downloadComplete' => true],
            recordChanges: ['target_folder' => 'Movies', 'import_state' => 'importing', 'next_attempt' => time() - 1]);
        $fixture['locks']->heldElsewhere = [hash('sha256', 'nddownloader_qbit/destination:alice:Movies')];
        $fixture['service']->process($record['task_id']);
        assert($fixture['repository']->getTask($record['task_id'])['import_state'] === 'pending');
    }

    public function testImportOfAKilledProcessIsRetriedSoon(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: ['status' => 'completed', 'downloadComplete' => true]);
        $fixture['storage']->progressReports = 1;
        $claimedUntil = null;
        $fixture['storage']->duringSync = static function () use ($fixture, $record, &$claimedUntil): void {
            $claimedUntil = $fixture['repository']->getTask($record['task_id'])['next_attempt'];
        };
        $fixture['service']->process($record['task_id']);
        assert($claimedUntil > time() + 300 && $claimedUntil <= time() + 600);
    }

    public function testLocksAreNotRenewedOnEveryProgressReport(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: ['status' => 'completed', 'downloadComplete' => true]);
        $fixture['storage']->progressReports = 500;
        $fixture['service']->process($record['task_id']);
        assert(count($fixture['locks']->changes) === 4, 'Imports of many small files must not flood the lock backend');
    }

    public function testImportContinuesWhenALockCannotBeRenewed(): void {
        $fixture = $this->createFixture();
        $record = $this->seedTask($fixture, remoteChanges: ['status' => 'completed', 'downloadComplete' => true]);
        $fixture['storage']->progressReports = 1;
        $fixture['locks']->renewalFails = [hash('sha256', 'nddownloader_qbit/task:' . $record['task_id'])];
        $fixture['service']->process($record['task_id']);
        assert($fixture['repository']->getTask($record['task_id'])['import_state'] === 'imported');
        assert(array_unique(array_column($fixture['locks']->changes, 0)) === [hash('sha256', 'nddownloader_qbit/destination:alice:')],
            'The other lock is still renewed');
    }
}

class TaskServiceTestMemoryConfig implements IConfig {
    private array $values = [];

    public function getAppValue(string $app, string $key, $default = null) {
        return $this->values[$app . ':' . $key] ?? $default;
    }

    public function setAppValue(string $app, string $key, $value) {
        $this->values[$app . ':' . $key] = $value;
    }

    public function deleteAppValue(string $app, string $key) {
        unset($this->values[$app . ':' . $key]);
    }

    public function getSystemValue(string $key, $default = null) {
        return $default;
    }
}

class TaskServiceTestCrypto implements ICrypto {
    public function encrypt(string $plainText, string $passphrase = ''): string {
        return 'enc:' . base64_encode($plainText);
    }

    public function decrypt(string $cipherText, string $passphrase = ''): string {
        if (!str_starts_with($cipherText, 'enc:')) {
            throw new RuntimeException('Invalid test ciphertext');
        }
        $plainText = base64_decode(substr($cipherText, 4), true);
        if ($plainText === false) {
            throw new RuntimeException('Invalid test ciphertext');
        }
        return $plainText;
    }
}

class TaskServiceTestRepository extends TaskOwnershipService {
    private array $records = [];

    public function __construct() {
    }

    public function createTask(array $task): void {
        $this->records[$task['task_id']] = $task;
    }

    public function getTask(string $taskId): ?array {
        return $this->records[$taskId] ?? null;
    }

    public function findByBackend(string $downloader, string $instance, string $backendId): ?array {
        foreach ($this->records as $record) {
            if ($record['downloader'] === $downloader && $record['backend_instance'] === $instance
                && $record['backend_id'] === $backendId) {
                return $record;
            }
        }
        return null;
    }

    public function getUserTasks(string $userId): array {
        return array_values(array_filter($this->records, static fn (array $record): bool => $record['user_id'] === $userId));
    }

    public function isFolderBusy(string $taskId, string $userId, string $targetFolder): bool {
        return array_filter($this->records, static fn (array $record): bool => $record['task_id'] !== $taskId
            && $record['user_id'] === $userId && $record['target_folder'] === $targetFolder
            && $record['import_state'] === 'importing' && (int)$record['next_attempt'] > time()) !== [];
    }

    public function getPendingTasks(int $limit = 100): array {
        $pending = array_values(array_filter($this->records, static fn (array $record): bool =>
            $record['downloader'] !== 'legacy' && ($record['import_state'] !== 'imported' || $record['delete_pending'])
            && (int)$record['next_attempt'] <= time()));
        return array_slice($pending, 0, $limit);
    }

    public function updateTask(string $taskId, array $fields): void {
        if (!isset($this->records[$taskId])) {
            return;
        }
        $this->records[$taskId] = array_replace($this->records[$taskId], $fields, ['updated_at' => time()]);
    }

    public function deleteTask(string $taskId): void {
        unset($this->records[$taskId]);
    }
}

class TaskServiceTestDownloaderRegistry extends DownloaderRegistry {
    private DownloaderConfig $settings;
    private array $clients;

    public array $getCalls = [];

    public function __construct(DownloaderConfig $settings, array $clients) {
        $this->settings = $settings;
        $this->clients = $clients;
    }

    public function get(string $id): DownloaderInterface {
        $this->getCalls[] = $id;
        $backend = $this->settings->getBackend($id);
        if (!$backend['enabled'] || !$backend['configured']) {
            throw new RuntimeException('Downloader is disabled or not configured');
        }
        if (!isset($this->clients[$id])) {
            throw new RuntimeException('Test downloader is unavailable');
        }
        return $this->clients[$id];
    }
}

class TaskServiceTestDownloader implements DownloaderInterface {
    public array $tasks = [];
    public array $submissions = [];
    public array $fetchCalls = [];
    public array $removeCalls = [];
    public array $pauseCalls = [];
    public array $resumeCalls = [];
    public ?array $lastSubmitted = null;
    public ?string $duplicateBackendId = null;
    public ?string $submitSaveDir = null;
    public ?string $lastSubmittedBackendId = null;
    public bool $keepAfterRemove = false;
    public ?RuntimeException $removeException = null;
    public ?\Throwable $submitException = null;
    public ?\Throwable $fetchException = null;
    public ?\Throwable $saveDirException = null;
    public bool $failLookupAfterRemove = false;

    private int $nextId = 0;

    public function __construct(private string $id) {
    }

    public static function taskData(string $backendId, string $saveDir, array $changes = []): array {
        return array_replace([
            'backendId' => $backendId, 'saveDir' => $saveDir, 'name' => 'Example download',
            'status' => 'downloading', 'downloadComplete' => false, 'seeding' => false,
            'progress' => 0.25, 'bytesDone' => 25, 'bytesTotal' => 100,
            'speedBps' => 10, 'uploadSpeedBps' => 0, 'etaSec' => 8,
            'canPause' => true, 'canResume' => false, 'files' => [],
        ], $changes);
    }

    public function putTask(string $backendId, array $task): void {
        $this->tasks[$backendId] = $task;
    }

    public function forgetTask(string $backendId): void {
        unset($this->tasks[$backendId]);
    }

    public function getId(): string {
        return $this->id;
    }

    public function testConnection(): array {
        return ['success' => true];
    }

    public function submit(array $input, string $saveDir, string $reference): array {
        $this->lastSubmitted = ['input' => $input, 'saveDir' => $saveDir, 'reference' => $reference];
        if ($this->duplicateBackendId !== null) {
            throw new DuplicateDownloadException($this->duplicateBackendId);
        }
        if ($this->submitException !== null) {
            throw $this->submitException;
        }

        $backendId = $this->id . '-remote-' . ++$this->nextId;
        $task = self::taskData($backendId, $this->submitSaveDir ?? $saveDir, [
            'name' => $input['filename'] !== '' ? $input['filename'] : 'New download',
        ]);
        $this->tasks[$backendId] = $task;
        $this->submissions[$reference] = $task;
        $this->lastSubmittedBackendId = $backendId;
        return ['backendId' => $backendId, 'reference' => $reference];
    }

    public function fetchTasks(array $backendIds): array {
        if ($this->fetchException !== null) {
            throw $this->fetchException;
        }
        $result = [];
        foreach ($backendIds as $backendId) {
            if (isset($this->tasks[$backendId])) {
                $result[$backendId] = $this->tasks[$backendId];
            }
        }
        return $result;
    }

    public function fetchTask(string $backendId): ?array {
        $this->fetchCalls[] = $backendId;
        if ($this->failLookupAfterRemove && $this->removeCalls !== []) {
            throw new RuntimeException('Connection lost after removal');
        }
        if ($this->fetchException !== null) {
            throw $this->fetchException;
        }
        return $this->tasks[$backendId] ?? null;
    }

    public function findSubmission(string $reference): ?array {
        if ($this->fetchException !== null) {
            throw $this->fetchException;
        }
        return $this->submissions[$reference] ?? null;
    }

    /** Lightweight lookup without file details; keeps working when full listings fail. */
    public function fetchSaveDir(string $backendId): ?string {
        if ($this->saveDirException !== null) {
            throw $this->saveDirException;
        }
        if ($this->failLookupAfterRemove && $this->removeCalls !== []) {
            throw new RuntimeException('Connection lost after removal');
        }
        return $this->tasks[$backendId]['saveDir'] ?? null;
    }

    public function pause(string $backendId): void {
        $this->pauseCalls[] = $backendId;
    }

    public function resume(string $backendId): void {
        $this->resumeCalls[] = $backendId;
    }

    public function remove(string $backendId): void {
        $this->removeCalls[] = $backendId;
        if ($this->removeException !== null) {
            throw $this->removeException;
        }
        if (!$this->keepAfterRemove) {
            unset($this->tasks[$backendId]);
        }
    }
}

class TaskServiceTestStorage extends StorageSyncService {
    public array $syncCalls = [];
    public array $deletedSources = [];
    public array $nextcloudFiles = [];
    public array $locksDuringSync = [];
    public ?RuntimeException $syncException = null;
    public int $progressReports = 0;
    public ?\Closure $duringSync = null;

    public function __construct(private TaskServiceTestLockingProvider $locks) {
    }

    public function sanitizeTargetFolder(?string $targetFolder): string {
        return trim((string)$targetFolder, '/');
    }

    public function syncCompletedTask(string $userId, array $task, string $targetSubfolder = '', ?callable $onProgress = null): array {
        for ($report = 0; $report < $this->progressReports; $report++) {
            $onProgress();
        }
        if ($this->duringSync !== null) {
            ($this->duringSync)();
        }
        $this->syncCalls[] = ['userId' => $userId, 'task' => $task, 'targetFolder' => $targetSubfolder];
        $this->locksDuringSync[] = array_keys($this->locks->held);
        if ($this->syncException !== null) {
            throw $this->syncException;
        }
        $name = (string)($task['name'] ?? 'example.bin');
        return ['synced' => true, 'destination' => ($targetSubfolder === '' ? 'Downloads' : $targetSubfolder) . '/' . $name];
    }

    public function deleteSourceFiles(array $task): void {
        $this->deletedSources[] = $task;
    }

    public array $leftoverCleanups = [];

    public function deleteImportLeftovers(array $record): void {
        $this->leftoverCleanups[] = $record['task_id'];
    }
}

class TaskServiceTestLockingProvider implements ILockingProvider {
    public array $acquiredPaths = [];
    public array $held = [];
    /** @var list<string> Paths locked by another process. */
    public array $heldElsewhere = [];
    /** @var list<array{string, int}> */
    public array $changes = [];
    /** @var list<string> Paths whose lock has expired. */
    public array $renewalFails = [];

    public function hideHeldLocks(): void {
        $this->held = [];
    }

    public function changeLock(string $path, int $targetType): void {
        if (in_array($path, $this->renewalFails, true) || !isset($this->held[$path]) || $this->held[$path] === $targetType) {
            throw new LockedException($path);
        }
        $this->changes[] = [$path, $targetType];
        $this->held[$path] = $targetType;
    }

    public function acquireLock(string $path, int $type, ?string $owner = null): void {
        assert(strlen($path) <= 64);
        if (in_array($path, $this->heldElsewhere, true)) {
            throw new LockedException($path);
        }
        $this->acquiredPaths[] = $path;
        $this->held[$path] = $type;
    }

    public function releaseLock(string $path, int $type, ?string $owner = null): void {
        unset($this->held[$path]);
    }
}

class TaskServiceTestJobList implements IJobList {
    public array $jobs = [];

    public function add($class, $arguments = null, ...$extra): void {
        $this->jobs[] = ['class' => $class, 'arguments' => $arguments];
    }
}

class TaskServiceTestLogger implements LoggerInterface {
    public function emergency($message, array $context = []): void {}
    public function alert($message, array $context = []): void {}
    public function critical($message, array $context = []): void {}
    public function error($message, array $context = []): void {}
    public function warning($message, array $context = []): void {}
    public function notice($message, array $context = []): void {}
    public function info($message, array $context = []): void {}
    public function debug($message, array $context = []): void {}
    public function log($level, $message, array $context = []): void {}
}
