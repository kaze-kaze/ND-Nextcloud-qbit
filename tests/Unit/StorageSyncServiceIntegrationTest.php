<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Tests\Unit;

use OCA\NdDownloaderQbit\Service\DownloaderConfig;
use OCA\NdDownloaderQbit\Service\StorageSyncService;
use OCA\NdDownloaderQbit\Tests\Support\InMemoryConfig;
use OCA\NdDownloaderQbit\Tests\Support\InMemoryCrypto;
use OCA\NdDownloaderQbit\Tests\Support\InMemoryTaskOwnershipService;
use OCA\NdDownloaderQbit\Tests\Support\TestLocalStorage;
use OCA\NdDownloaderQbit\Tests\Support\TestLogger;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use RuntimeException;

class StorageSyncServiceIntegrationTest {
	private function removeDirRecursive(string $dir): void {
		if (!is_dir($dir) || is_link($dir)) {
			@unlink($dir);
			return;
		}
		$items = scandir($dir);
		if ($items === false) {
			return;
		}
		foreach ($items as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}
			$path = $dir . DIRECTORY_SEPARATOR . $item;
			if (is_dir($path) && !is_link($path)) {
				$this->removeDirRecursive($path);
			} else {
				@unlink($path);
			}
		}
		@rmdir($dir);
	}

	private function createFixture(string $userId = 'alice', string $taskId = 'task-storage-1'): array {
	$tempDir = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'nd_storage_' . bin2hex(random_bytes(8));
		$downloadDir = '/downloads/aria2';
		$localDir = $tempDir . DIRECTORY_SEPARATOR . 'local';
		$sourceDir = $downloadDir . '/nddownloader_qbit/' . substr(hash('sha256', $userId), 0, 20) . '/' . $taskId;
		$sourceLocalDir = $localDir . '/nddownloader_qbit/' . substr(hash('sha256', $userId), 0, 20) . '/' . $taskId;
		mkdir($sourceLocalDir, 0777, true);

		$appConfig = new InMemoryConfig();
		$config = new DownloaderConfig($appConfig, new InMemoryCrypto());
		$config->save(['aria2' => [
			'enabled' => true,
			'endpoint' => 'http://aria2.invalid:6800/jsonrpc',
			'secret' => 'test-only-secret',
			'downloadDir' => $downloadDir,
			'localDir' => $localDir,
		]], 'aria2');
		$backend = $config->getBackend('aria2');

		$userRoot = new Folder('/' . $userId . '/files', 'files');
		$rootFolder = new class($userRoot) implements IRootFolder {
			public function __construct(private Folder $folder) {
			}

			public function getUserFolder(string $uid): Folder {
				return $this->folder;
			}
		};

		$tasks = new InMemoryTaskOwnershipService();
		$tasks->seedTask([
			'task_id' => $taskId,
			'user_id' => $userId,
			'downloader' => 'aria2',
			'backend_instance' => $backend['instanceId'],
			'source_dir' => $sourceDir,
			'import_manifest' => null,
			'destination' => '',
		]);

		return [
			'service' => new StorageSyncService($rootFolder, new TestLogger(), $config, $tasks),
			'config' => $config,
			'appConfig' => $appConfig,
			'tasks' => $tasks,
			'userRoot' => $userRoot,
			'tempDir' => $tempDir,
			'localDir' => $localDir,
			'sourceDir' => $sourceDir,
			'sourceLocalDir' => $sourceLocalDir,
			'userId' => $userId,
			'taskId' => $taskId,
			'backendInstance' => $backend['instanceId'],
		];
	}

	private function writeSource(array $fixture, string $relativePath, string $content): string {
		$path = $fixture['sourceLocalDir'] . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
		$parent = dirname($path);
		if (!is_dir($parent)) {
			mkdir($parent, 0777, true);
		}
		file_put_contents($path, $content);
		return $path;
	}

	private function taskFile(array $fixture, string $relativePath, int $size, bool $selected = true, bool $completed = true): array {
		return [
			'path' => rtrim($fixture['sourceDir'], '/') . '/' . $relativePath,
			'relativePath' => $relativePath,
			'size' => $size,
			'selected' => $selected,
			'completed' => $completed,
		];
	}

	private function task(array $fixture, array $files, string $name = 'archive'): array {
		return [
			'id' => $fixture['taskId'],
			'downloader' => 'aria2',
			'backendInstance' => $fixture['backendInstance'],
			'sourceDir' => $fixture['sourceDir'],
			'name' => $name,
			'downloadComplete' => true,
			'files' => $files,
		];
	}

	private function vfsFile(Folder $root, string $path): File {
		$segments = explode('/', $path);
		$name = array_pop($segments);
		$folder = $root;
		foreach ($segments as $segment) {
			$node = $folder->get($segment);
			assert($node instanceof Folder);
			$folder = $node;
		}
		$file = $folder->get((string)$name);
		assert($file instanceof File);
		return $file;
	}

	private function putVfsFile(File $file, string $content): void {
		$stream = fopen('php://temp', 'w+b');
		assert(is_resource($stream));
		fwrite($stream, $content);
		rewind($stream);
		$file->putContent($stream);
		fclose($stream);
	}

	public function testImportsIntoUserRootAndKeepsSource(): void {
		$fixture = $this->createFixture();
		try {
			$content = 'ISO-PAYLOAD-BYTES-12345';
			$source = $this->writeSource($fixture, 'ubuntu-server.iso', $content);
			$result = $fixture['service']->syncCompletedTask(
				$fixture['userId'],
				$this->task($fixture, [$this->taskFile($fixture, 'ubuntu-server.iso', strlen($content))], 'ubuntu-server.iso'),
				''
			);

			assert($result['synced'] === true, $result['message'] ?? 'Import should succeed');
			assert($result['destination'] === 'ubuntu-server.iso', 'An empty target must resolve to the user root');
			$file = $this->vfsFile($fixture['userRoot'], 'ubuntu-server.iso');
			assert($file->getContent() === $content);
			assert($file->lastPutContentReceivedResource === true, 'VFS writes must use File::putContent(resource)');
			assert(file_exists($source), 'Import must preserve the downloader source');
			assert($fixture['tasks']->records[$fixture['taskId']]['destination'] === 'ubuntu-server.iso');
			$manifest = json_decode($fixture['tasks']->records[$fixture['taskId']]['import_manifest'], true, 512, JSON_THROW_ON_ERROR);
			assert(count($manifest['files']) === 1);
			assert(reset($manifest['files'])['status'] === 'imported');
		} finally {
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testSameNamedFilesUseOneCollisionRenamedRootFolder(): void {
		$fixture = $this->createFixture(taskId: 'task-same-name-1');
		try {
			$fixture['userRoot']->newFolder('archive');
			$first = 'first copy';
			$second = 'second copy';
			$this->writeSource($fixture, 'one/duplicate.txt', $first);
			$this->writeSource($fixture, 'two/duplicate.txt', $second);
			$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
				$this->taskFile($fixture, 'one/duplicate.txt', strlen($first)),
				$this->taskFile($fixture, 'two/duplicate.txt', strlen($second)),
			], 'archive'));

			assert($result['synced'] === true, $result['message'] ?? 'Multi-file import should succeed');
			assert($result['destination'] === 'archive (1)');
			assert($this->vfsFile($fixture['userRoot'], 'archive (1)/one/duplicate.txt')->getContent() === $first);
			assert($this->vfsFile($fixture['userRoot'], 'archive (1)/two/duplicate.txt')->getContent() === $second);
		} finally {
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testRetryRecoversWhenRootFolderIdWasNotPersisted(): void {
		$this->assertRootCreationCrashRecovers(false);
	}

	public function testRootCreationCrashRecoveryPreservesUnownedUserContent(): void {
		$this->assertRootCreationCrashRecovers(true);
	}

	private function assertRootCreationCrashRecovers(bool $withUserContent): void {
		$fixture = $this->createFixture(taskId: 'task-root-crash-1');
		try {
			$contents = ['bundle/first.txt' => 'first payload', 'bundle/nested/second.txt' => 'second payload'];
			$files = [];
			foreach ($contents as $path => $content) {
				$this->writeSource($fixture, $path, $content);
				$files[] = $this->taskFile($fixture, $path, strlen($content));
			}
			$task = $this->task($fixture, $files, 'bundle');
			$durableManifest = null;
			$interrupted = false;
			$fixture['tasks']->onUpdate = static function (string $taskId, array $fields, InMemoryTaskOwnershipService $tasks) use (&$durableManifest, &$interrupted): void {
				if (!isset($fields['import_manifest'])) {
					return;
				}
				$manifest = json_decode($fields['import_manifest'], true, 512, JSON_THROW_ON_ERROR);
				if ($manifest['rootFolderId'] === null) {
					$durableManifest = $fields['import_manifest'];
					return;
				}
				// The fake applies updates before this hook. Restore the last durable journal,
				// including during error handling, to model a crash before the ID is committed.
				assert(is_string($durableManifest));
				$tasks->records[$taskId]['import_manifest'] = $durableManifest;
				$interrupted = true;
				throw new RuntimeException('Simulated interruption before persisting root folder ID');
			};

			$first = $fixture['service']->syncCompletedTask($fixture['userId'], $task, 'Downloads');
			assert($interrupted && $first['synced'] === false, 'The root creation crash must be exercised');
			$before = json_decode($fixture['tasks']->records[$fixture['taskId']]['import_manifest'], true, 512, JSON_THROW_ON_ERROR);
			assert($before['rootFolderId'] === null);
			$downloads = $fixture['userRoot']->get('Downloads');
			assert($downloads instanceof Folder);
			$unownedRoot = $downloads->get('bundle');
			assert($unownedRoot instanceof Folder);
			assert($unownedRoot->getChildren() === [], 'No import file may be created before persisting the root ID');
			if ($withUserContent) {
				$this->putVfsFile($unownedRoot->newFile('first.txt'), 'user content must survive');
				// An older failed retry may have recorded failure without creating any file.
				$firstFileId = array_key_first($before['files']);
				$before['files'][$firstFileId]['status'] = 'failed';
				$fixture['tasks']->records[$fixture['taskId']]['import_manifest'] = json_encode($before, JSON_THROW_ON_ERROR);
			}
			$existingNames = $unownedRoot->getChildren();
			$reservedRoot = $downloads->newFolder('bundle (1)');
			$replanned = false;
			$fixture['tasks']->onUpdate = static function (string $taskId, array $fields) use (&$replanned, $downloads, $before): void {
				if (!isset($fields['import_manifest'])) {
					return;
				}
				$manifest = json_decode($fields['import_manifest'], true, 512, JSON_THROW_ON_ERROR);
				if ($manifest['rootName'] !== $before['rootName'] && $manifest['rootFolderId'] === null) {
					assert(!$downloads->nodeExists($manifest['rootName']), 'Persist the new plan before creating its root');
					foreach ($manifest['files'] as $fileId => $file) {
						assert($file['targetSegments'] === array_merge([$manifest['rootName']], $file['pathUnderRoot']));
						assert($file['source'] === $before['files'][$fileId]['source'], 'Replanning must preserve source signatures');
						assert($file['tempId'] === null && $file['destinationId'] === null);
					}
					$replanned = true;
				}
			};

			$second = $fixture['service']->syncCompletedTask($fixture['userId'], $task, 'Downloads');
			assert($second['synced'] === true, $second['message'] ?? 'Retry should import into a new root');
			assert($replanned, 'Retry must persist a replacement root plan');
			assert($second['destination'] === 'Downloads/bundle (2)');
			assert($second['fileName'] === 'bundle (2)');
			assert($downloads->get('bundle') === $unownedRoot, 'Never replace the root whose ownership was not recorded');
			assert($unownedRoot->getChildren() === $existingNames, 'Never import into or remove the unowned root');
			assert($downloads->get('bundle (1)') === $reservedRoot);
			assert($reservedRoot->getChildren() === []);
			if ($withUserContent) {
				assert($this->vfsFile($unownedRoot, 'first.txt')->getContent() === 'user content must survive');
			}
			foreach ($contents as $path => $content) {
				$destination = 'Downloads/bundle (2)/' . substr($path, strlen('bundle/'));
				assert($this->vfsFile($fixture['userRoot'], $destination)->getContent() === $content);
				assert(file_exists($fixture['sourceLocalDir'] . '/' . $path));
			}
			$after = json_decode($fixture['tasks']->records[$fixture['taskId']]['import_manifest'], true, 512, JSON_THROW_ON_ERROR);
			assert($after['rootFolderId'] === (string)$downloads->get('bundle (2)')->getId());
			assert($fixture['tasks']->records[$fixture['taskId']]['destination'] === $second['destination']);
			foreach ($after['files'] as $entry) {
				assert($entry['status'] === 'imported');
				assert($entry['targetSegments'][0] === 'bundle (2)');
			}

			$fixture['tasks']->onUpdate = null;
			$third = $fixture['service']->syncCompletedTask($fixture['userId'], $task, 'Downloads');
			assert($third['synced'] === true && $third['destination'] === $second['destination']);
			assert($third['files'] === $second['files'], 'A completed retry must reuse the same destinations');
			assert($fixture['tasks']->records[$fixture['taskId']]['import_manifest'] === json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
			assert(!$downloads->nodeExists('bundle (3)'), 'A completed retry must not create another root');
		} finally {
			$fixture['tasks']->onUpdate = null;
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testUnrecordedRootCannotBeReplannedAfterFileCreation(): void {
		$fixture = $this->createFixture(taskId: 'task-root-progress-1');
		try {
			$content = 'partially imported payload';
			$this->writeSource($fixture, 'bundle/nested/file.txt', $content);
			$task = $this->task($fixture, [$this->taskFile($fixture, 'bundle/nested/file.txt', strlen($content))], 'bundle');
			// Crash right after the temporary file was fully written, before it is moved into place.
			$interrupted = false;
			$fixture['tasks']->onUpdate = static function (string $taskId, array $fields) use (&$interrupted): void {
				if ($interrupted || !isset($fields['import_manifest'])) {
					return;
				}
				$journal = json_decode($fields['import_manifest'], true, 512, JSON_THROW_ON_ERROR);
				if ((reset($journal['files'])['status'] ?? '') === 'written') {
					$interrupted = true;
					throw new RuntimeException('Simulated interruption after writing the temporary file');
				}
			};
			$first = $fixture['service']->syncCompletedTask($fixture['userId'], $task);
			$fixture['tasks']->onUpdate = null;
			assert($interrupted && $first['synced'] === false);
			$manifest = json_decode($fixture['tasks']->records[$fixture['taskId']]['import_manifest'], true, 512, JSON_THROW_ON_ERROR);
			$entry = reset($manifest['files']);
			assert($entry['tempId'] !== null && $entry['status'] === 'failed');
			$temp = $this->vfsFile($fixture['userRoot'], 'bundle/nested/' . $entry['tempName']);
			$partialContent = $temp->getContent();
			// A journal with file progress but no root identity is ambiguous, not a fresh plan.
			$manifest['rootFolderId'] = null;
			$fixture['tasks']->records[$fixture['taskId']]['import_manifest'] = json_encode($manifest, JSON_THROW_ON_ERROR);

			$retry = $fixture['service']->syncCompletedTask($fixture['userId'], $task);
			assert($retry['synced'] === false && $retry['error'] === 'destination_conflict');
			assert(!$fixture['userRoot']->nodeExists('bundle (1)'), 'Recorded file progress prevents root replanning');
			assert($temp->getContent() === $partialContent, 'Ambiguous progress must not be overwritten');
			$after = json_decode($fixture['tasks']->records[$fixture['taskId']]['import_manifest'], true, 512, JSON_THROW_ON_ERROR);
			assert($after['rootName'] === $manifest['rootName']);
			assert(reset($after['files'])['tempId'] === $entry['tempId']);
		} finally {
			$fixture['tasks']->onUpdate = null;
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testImportsZeroByteFileAndPreservesEmptySource(): void {
		$fixture = $this->createFixture(taskId: 'task-empty-1');
		try {
			$source = $this->writeSource($fixture, 'empty.bin', '');
			$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
				$this->taskFile($fixture, 'empty.bin', 0),
			], 'empty.bin'));

			assert($result['synced'] === true, $result['message'] ?? 'Zero-byte import should succeed');
			$file = $this->vfsFile($fixture['userRoot'], 'empty.bin');
			assert($file->getSize() === 0);
			assert($file->getContent() === '');
			assert(file_exists($source));
		} finally {
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testPartialVfsWriteRemovesTemporaryFileAndRetryCompletes(): void {
		$fixture = $this->createFixture(taskId: 'task-retry-1');
		try {
			$content = 'retry-me-with-the-complete-payload';
			$source = $this->writeSource($fixture, 'retry.bin', $content);
			$task = $this->task($fixture, [$this->taskFile($fixture, 'retry.bin', strlen($content))], 'retry.bin');
			File::$simulatePartialWriteFailure = true;
			$first = $fixture['service']->syncCompletedTask($fixture['userId'], $task);
			assert($first['synced'] === false, 'Injected interrupted write must fail the first attempt');
			$before = json_decode($fixture['tasks']->records[$fixture['taskId']]['import_manifest'], true, 512, JSON_THROW_ON_ERROR);
			$fileId = array_key_first($before['files']);
			$tempName = $before['files'][$fileId]['tempName'];
			assert($before['files'][$fileId]['tempId'] === null, 'A partially written temporary file is removed');
			assert($before['files'][$fileId]['status'] === 'failed');
			assert(!$fixture['userRoot']->nodeExists($tempName), 'No hidden partial file may keep occupying quota');

			$second = $fixture['service']->syncCompletedTask($fixture['userId'], $task);
			assert($second['synced'] === true, $second['message'] ?? 'Retry should complete the import');
			$after = json_decode($fixture['tasks']->records[$fixture['taskId']]['import_manifest'], true, 512, JSON_THROW_ON_ERROR);
			assert($after['files'][$fileId]['tempName'] === $tempName);
			assert($after['files'][$fileId]['status'] === 'imported');
			assert(!$fixture['userRoot']->nodeExists($tempName));
			assert($this->vfsFile($fixture['userRoot'], 'retry.bin')->getContent() === $content);
			assert(file_exists($source));
		} finally {
			File::$simulatePartialWriteFailure = false;
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testRetryRecoversWhenImportManifestWriteFailsAfterMove(): void {
		$fixture = $this->createFixture(taskId: 'task-move-retry-1');
		try {
			$content = 'recover after the move';
			$source = $this->writeSource($fixture, 'recover.txt', $content);
			$task = $this->task($fixture, [$this->taskFile($fixture, 'recover.txt', strlen($content))], 'recover.txt');
			$interrupted = false;
			$fixture['tasks']->onUpdate = static function (string $taskId, array $fields) use (&$interrupted): void {
				if ($interrupted || !isset($fields['import_manifest'])) {
					return;
				}
				$manifest = json_decode($fields['import_manifest'], true, 512, JSON_THROW_ON_ERROR);
				foreach ($manifest['files'] as $file) {
					if (($file['status'] ?? '') === 'imported') {
						$interrupted = true;
						throw new RuntimeException('Simulated process interruption after VFS move');
					}
				}
			};

			$first = $fixture['service']->syncCompletedTask($fixture['userId'], $task);
			assert($interrupted);
			assert($first['synced'] === false, 'Manifest persistence interruption must be surfaced');
			$nodeId = $this->vfsFile($fixture['userRoot'], 'recover.txt')->getId();
			$fixture['tasks']->onUpdate = null;

			$second = $fixture['service']->syncCompletedTask($fixture['userId'], $task);
			assert($second['synced'] === true, $second['message'] ?? 'Retry should verify the moved VFS node');
			assert($this->vfsFile($fixture['userRoot'], 'recover.txt')->getId() === $nodeId);
			assert($this->vfsFile($fixture['userRoot'], 'recover.txt')->getContent() === $content);
			assert(file_exists($source));
		} finally {
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testDestinationConflictDoesNotOverwriteExistingVfsFile(): void {
		$fixture = $this->createFixture(taskId: 'task-conflict-1');
		try {
			$content = 'download payload';
			$source = $this->writeSource($fixture, 'planned.txt', $content);
			$injected = false;
			$fixture['tasks']->onUpdate = function (string $taskId, array $fields) use (&$injected, $fixture): void {
				if ($injected || !isset($fields['import_manifest'])) {
					return;
				}
				$manifest = json_decode($fields['import_manifest'], true, 512, JSON_THROW_ON_ERROR);
				$entry = reset($manifest['files']);
				$name = end($entry['targetSegments']);
				$conflict = $fixture['userRoot']->newFile((string)$name);
				$this->putVfsFile($conflict, 'pre-existing user content');
				$injected = true;
			};

			$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
				$this->taskFile($fixture, 'planned.txt', strlen($content)),
			], 'planned.txt'));
			assert($injected);
			assert($result['synced'] === false);
			assert($result['error'] === 'destination_conflict');
			assert($this->vfsFile($fixture['userRoot'], 'planned.txt')->getContent() === 'pre-existing user content');
			assert(file_exists($source));
		} finally {
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testRejectsSymlinkAsSourceAndDoesNotCopyItsTarget(): void {
		$fixture = $this->createFixture(taskId: 'task-symlink-1');
		$outside = $fixture['tempDir'] . DIRECTORY_SEPARATOR . 'outside.txt';
		try {
			file_put_contents($outside, 'outside payload');
			$link = $fixture['sourceLocalDir'] . DIRECTORY_SEPARATOR . 'linked.txt';
			assert(symlink($outside, $link));
			$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
				$this->taskFile($fixture, 'linked.txt', strlen('outside payload')),
			], 'linked.txt'));

			assert($result['synced'] === false);
			assert($result['error'] === 'source_unavailable');
			assert(is_link($link));
			assert(file_get_contents($outside) === 'outside payload');
			assert(!$fixture['userRoot']->nodeExists('linked.txt'));
		} finally {
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testDeleteSourceFilesRemovesOnlyListedRegularFiles(): void {
		$fixture = $this->createFixture(taskId: 'task-delete-1');
		try {
			$selected = $this->writeSource($fixture, 'selected.bin', 'selected');
			$unselected = $this->writeSource($fixture, 'unselected.bin', 'unselected');
			$unlisted = $this->writeSource($fixture, 'unlisted.bin', 'keep');
			$task = $this->task($fixture, [
				$this->taskFile($fixture, 'selected.bin', 8, true),
				$this->taskFile($fixture, 'unselected.bin', 10, false),
			]);

			$fixture['service']->deleteSourceFiles($task);
			assert(!file_exists($selected));
			assert(!file_exists($unselected), 'Cleanup follows the complete backend manifest, including unselected files');
			assert(file_exists($unlisted), 'Cleanup must not recurse into unlisted files');
		} finally {
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testDeleteSourceFilesLeavesSymlinksAndReportsFailure(): void {
		$fixture = $this->createFixture(taskId: 'task-delete-link-1');
		$outside = $fixture['tempDir'] . DIRECTORY_SEPARATOR . 'outside.bin';
		try {
			file_put_contents($outside, 'keep outside');
			$link = $fixture['sourceLocalDir'] . DIRECTORY_SEPARATOR . 'link.bin';
			assert(symlink($outside, $link));
			$regular = $this->writeSource($fixture, 'regular.bin', 'remove');
			$task = $this->task($fixture, [
				$this->taskFile($fixture, 'link.bin', strlen('keep outside')),
				$this->taskFile($fixture, 'regular.bin', strlen('remove')),
			]);

			try {
				$fixture['service']->deleteSourceFiles($task);
				throw new \Exception('Expected unsafe symlink cleanup to fail');
			} catch (RuntimeException $e) {
				assert(str_contains($e->getMessage(), 'Source cleanup failed'));
			}
			assert(is_link($link));
			assert(file_get_contents($outside) === 'keep outside');
			assert(!file_exists($regular));
		} finally {
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testDeleteSourceFilesTreatsMissingTaskDirectoryAsAlreadyClean(): void {
		$fixture = $this->createFixture(taskId: 'task-delete-missing-1');
		try {
			$this->removeDirRecursive($fixture['sourceLocalDir']);
			$fixture['service']->deleteSourceFiles($this->task($fixture, [
				$this->taskFile($fixture, 'never-written.bin', 4, true, false),
				// A finished empty file proves no data either.
				$this->taskFile($fixture, 'empty.bin', 0),
			]));
			assert(!file_exists($fixture['sourceLocalDir']));
		} finally {
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testDeleteSourceFilesDistinguishesDeniedAccessFromMissingFiles(): void {
		foreach ([0000, 0400] as $mode) {
			$fixture = $this->createFixture(taskId: 'task-delete-permission');
			$directory = $fixture['sourceLocalDir'] . '/restricted';
			try {
				$source = $this->writeSource($fixture, 'restricted/payload.bin', 'keep until accessible');
				$task = $this->task($fixture, [
					$this->taskFile($fixture, 'restricted/payload.bin', 21),
					$this->taskFile($fixture, 'never-created/payload.bin', 4, true, false),
				]);
				assert(chmod($directory, $mode));
				clearstatcache();
				assert(@lstat($source) === false, 'Run permission regressions as an unprivileged user');
				try {
					$fixture['service']->deleteSourceFiles($task);
					throw new \Exception('Expected inaccessible source cleanup to fail');
				} catch (RuntimeException $e) {
					assert(str_contains($e->getMessage(), 'Source cleanup failed'));
				}
				assert(chmod($directory, 0700));
				assert(file_get_contents($source) === 'keep until accessible');
				$fixture['service']->deleteSourceFiles($task);
				assert(!file_exists($source));
			} finally {
				chmod($directory, 0700);
				$this->removeDirRecursive($fixture['tempDir']);
			}
		}
	}

	public function testDeleteSourceFilesFailsWhenCompletedDataIsUnreachable(): void {
		$fixture = $this->createFixture(taskId: 'task-delete-unreachable-1');
		try {
			// For example an unmounted staging volume: the downloader reported finished data.
			$this->removeDirRecursive($fixture['sourceLocalDir']);
			try {
				$fixture['service']->deleteSourceFiles($this->task($fixture, [
					$this->taskFile($fixture, 'finished.bin', 4),
				]));
				throw new \Exception('Expected cleanup of unreachable completed data to fail');
			} catch (RuntimeException $e) {
				assert(str_contains($e->getMessage(), 'Source cleanup failed'));
			}
		} finally {
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testPaddingFilesListedByTheDownloaderAreNotImported(): void {
		$fixture = $this->createFixture(taskId: 'task-padding-1');
		try {
			$this->writeSource($fixture, 'bundle/a.bin', 'first');
			$this->writeSource($fixture, 'bundle/.pad/3', "\0\0\0");
			$this->writeSource($fixture, 'bundle/b.bin', 'second');
			$bitComet = '_____padding_file_0_如果您看到此文件，请升级到BitComet(比特彗星)0.85或以上版本____';
			$this->writeSource($fixture, 'bundle/' . $bitComet, "\0\0");
			$padding = $this->taskFile($fixture, 'bundle/.pad/3', 3);
			$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
				$this->taskFile($fixture, 'bundle/a.bin', 5),
				$padding,
				$this->taskFile($fixture, 'bundle/b.bin', 6),
				$padding,
				$this->taskFile($fixture, 'bundle/' . $bitComet, 2),
			], 'bundle'));

			assert($result['synced'] === true, $result['message'] ?? 'Import with padding entries should succeed');
			assert($this->vfsFile($fixture['userRoot'], 'bundle/a.bin')->getContent() === 'first');
			assert($this->vfsFile($fixture['userRoot'], 'bundle/b.bin')->getContent() === 'second');
			assert(!$this->vfsFolderHas($fixture['userRoot'], 'bundle', '.pad'));
			assert(!$this->vfsFolderHas($fixture['userRoot'], 'bundle', $bitComet));
		} finally {
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	private function vfsFolderHas(Folder $root, string $folder, string $name): bool {
		$node = $root->get($folder);
		assert($node instanceof Folder);
		return $node->nodeExists($name);
	}

	public function testDeleteSourceFilesSkipsEntriesThatNameNoStagedFile(): void {
		$fixture = $this->createFixture(taskId: 'task-delete-placeholder-1');
		try {
			$staged = $this->writeSource($fixture, 'staged.bin', 'remove me');
			$fixture['service']->deleteSourceFiles($this->task($fixture, [
				['path' => '[METADATA]' . str_repeat('a', 40), 'relativePath' => '[METADATA]' . str_repeat('a', 40), 'size' => 0],
				['path' => '', 'relativePath' => '', 'size' => 0],
				$this->taskFile($fixture, 'staged.bin', 9),
			]));
			assert(!file_exists($staged));
		} finally {
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testDeleteImportLeftoversRemovesUnfinishedTemporaryFileOnly(): void {
		$fixture = $this->createFixture(taskId: 'task-leftover-1');
		try {
			$this->writeSource($fixture, 'pending.bin', 'pending payload');
			$interrupted = false;
			$fixture['tasks']->onUpdate = static function (string $taskId, array $fields) use (&$interrupted): void {
				if ($interrupted || !isset($fields['import_manifest'])) {
					return;
				}
				$journal = json_decode($fields['import_manifest'], true, 512, JSON_THROW_ON_ERROR);
				if ((reset($journal['files'])['status'] ?? '') === 'written') {
					$interrupted = true;
					throw new RuntimeException('Simulated interruption before moving the temporary file');
				}
			};
			$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
				$this->taskFile($fixture, 'pending.bin', strlen('pending payload')),
			], 'pending.bin'));
			$fixture['tasks']->onUpdate = null;
			assert($interrupted && $result['synced'] === false);
			$journal = json_decode($fixture['tasks']->records[$fixture['taskId']]['import_manifest'], true, 512, JSON_THROW_ON_ERROR);
			$entry = reset($journal['files']);
			assert($fixture['userRoot']->nodeExists($entry['tempName']));
			$this->putVfsFile($fixture['userRoot']->newFile('keep.bin'), 'user file');

			$fixture['service']->deleteImportLeftovers($fixture['tasks']->records[$fixture['taskId']]);

			assert(!$fixture['userRoot']->nodeExists($entry['tempName']));
			assert($this->vfsFile($fixture['userRoot'], 'keep.bin')->getContent() === 'user file');
		} finally {
			$fixture['tasks']->onUpdate = null;
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testDeleteImportLeftoversKeepsCompletedImports(): void {
		$fixture = $this->createFixture(taskId: 'task-leftover-2');
		try {
			$this->writeSource($fixture, 'done.bin', 'done payload');
			$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
				$this->taskFile($fixture, 'done.bin', strlen('done payload')),
			], 'done.bin'));
			assert($result['synced'] === true);

			$fixture['service']->deleteImportLeftovers($fixture['tasks']->records[$fixture['taskId']]);

			assert($this->vfsFile($fixture['userRoot'], 'done.bin')->getContent() === 'done payload');
		} finally {
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testPermissionChangeAfterPlanningDoesNotBlockRetry(): void {
		$fixture = $this->createFixture(taskId: 'task-chmod-1');
		try {
			$content = 'payload whose permissions get fixed';
			$source = $this->writeSource($fixture, 'chmod.bin', $content);
			$task = $this->task($fixture, [$this->taskFile($fixture, 'chmod.bin', strlen($content))], 'chmod.bin');
			$interrupted = false;
			$fixture['tasks']->onUpdate = static function (string $taskId, array $fields) use (&$interrupted): void {
				if ($interrupted || !isset($fields['import_manifest'])) {
					return;
				}
				$interrupted = true;
				throw new RuntimeException('Simulated failure right after planning');
			};
			$first = $fixture['service']->syncCompletedTask($fixture['userId'], $task);
			$fixture['tasks']->onUpdate = null;
			assert($interrupted && $first['synced'] === false);

			// chmod changes ctime but neither content nor identity.
			sleep(1);
			clearstatcache(true, $source);
			$ctimeBefore = filectime($source);
			chmod($source, 0640);
			clearstatcache(true, $source);
			assert(filectime($source) !== $ctimeBefore);

			$second = $fixture['service']->syncCompletedTask($fixture['userId'], $task);
			assert($second['synced'] === true, $second['message'] ?? 'Retry should survive a permission change');
			assert($this->vfsFile($fixture['userRoot'], 'chmod.bin')->getContent() === $content);
		} finally {
			$fixture['tasks']->onUpdate = null;
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	/** Runs a test against a local Nextcloud data directory, by default next to the staged files. */
	private function withLocalStorage(string $taskId, callable $test, array $wrappers = [], ?string $dataDir = null): void {
		$fixture = $this->createFixture(taskId: $taskId);
		$dataDir ??= $fixture['tempDir'] . '/data';
		mkdir($dataDir, 0777, true);
		$storage = new TestLocalStorage($dataDir, $wrappers);
		Node::$storage = $storage;
		try {
			$test($fixture, $storage);
		} finally {
			Node::$storage = null;
			Folder::$freeSpace = -3;
			$this->removeDirRecursive($dataDir);
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	private function manifest(array $fixture): array {
		return json_decode($fixture['tasks']->records[$fixture['taskId']]['import_manifest'], true, 512, JSON_THROW_ON_ERROR);
	}

	public function testLocalStorageImportsWithoutStreamingOrHashing(): void {
		$this->withLocalStorage('task-clone-1', function (array $fixture, TestLocalStorage $storage): void {
			$content = random_bytes(300000);
			$source = $this->writeSource($fixture, 'show/episode.mkv', $content);
			$this->writeSource($fixture, 'show/empty.nfo', '');
			$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
				$this->taskFile($fixture, 'show/episode.mkv', strlen($content)),
				$this->taskFile($fixture, 'show/empty.nfo', 0),
			], 'show'));

			assert($result['synced'] === true, $result['message'] ?? 'Local import should succeed');
			$file = $this->vfsFile($fixture['userRoot'], 'show/episode.mkv');
			assert($file->getContent() === $content);
			assert($this->vfsFile($fixture['userRoot'], 'show/empty.nfo')->getContent() === '');
			assert($file->lastPutContentReceivedResource === false, 'Local files must not be streamed through Nextcloud');
			assert(count($storage->updated) === 2, 'The file cache must learn about directly written files');
			assert(file_get_contents($source) === $content, 'The source stays available for seeding');
			foreach ($this->manifest($fixture)['files'] as $entry) {
				assert($entry['status'] === 'imported');
				assert($entry['source']['sha256'] === null, 'A clone needs no checksum pass');
			}
		});
	}

	public function testImportedCopyIsIndependentOfTheSource(): void {
		$this->withLocalStorage('task-clone-independent', function (array $fixture): void {
			$source = $this->writeSource($fixture, 'file.bin', 'original');
			$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
				$this->taskFile($fixture, 'file.bin', 8),
			], 'file.bin'));
			assert($result['synced'] === true);
			file_put_contents($source, 'modified');
			assert($this->vfsFile($fixture['userRoot'], 'file.bin')->getContent() === 'original');
		});
	}

	/** Storage that cannot take a direct clone keeps the streamed, checksum-verified copy. */
	private function assertStreamedImport(array $fixture, TestLocalStorage $storage): void {
		$this->writeSource($fixture, 'file.bin', 'streamed content');
		$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
			$this->taskFile($fixture, 'file.bin', 16),
		], 'file.bin'));
		assert($result['synced'] === true, $result['message'] ?? 'Streamed import should succeed');
		$file = $this->vfsFile($fixture['userRoot'], 'file.bin');
		assert($file->getContent() === 'streamed content');
		assert($file->lastPutContentReceivedResource === true);
		assert($storage->updated === []);
		$entry = array_values($this->manifest($fixture)['files'])[0];
		assert($entry['source']['sha256'] === hash('sha256', 'streamed content'));
	}

	public function testEncryptedStorageIsNeverWrittenDirectly(): void {
		$this->withLocalStorage('task-clone-encrypted', $this->assertStreamedImport(...),
			['OC\\Files\\Storage\\Wrapper\\Encryption']);
	}

	public function testScanningStorageIsOnlyWrittenDirectlyWhenAllowed(): void {
		$wrappers = ['OCA\\Files_Antivirus\\AvirWrapper'];
		$this->withLocalStorage('task-clone-scanned', $this->assertStreamedImport(...), $wrappers);
		$this->withLocalStorage('task-clone-allowed', function (array $fixture, TestLocalStorage $storage): void {
			$fixture['appConfig']->setAppValue('nddownloader_qbit', 'direct_local_import', 'yes');
			$this->writeSource($fixture, 'file.bin', 'content');
			$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
				$this->taskFile($fixture, 'file.bin', 7),
			], 'file.bin'));
			assert($result['synced'] === true);
			assert(count($storage->updated) === 1);
		}, $wrappers);
	}

	public function testStorageOnAnotherDeviceIsStreamed(): void {
		$shared = '/dev/shm';
		if (!is_dir($shared) || !is_writable($shared) || stat($shared)['dev'] === stat(sys_get_temp_dir())['dev']) {
			return;
		}
		$this->withLocalStorage('task-clone-device', $this->assertStreamedImport(...), [],
			$shared . '/nd_storage_' . bin2hex(random_bytes(8)));
	}

	public function testDirectImportCanBeSwitchedOff(): void {
		$this->withLocalStorage('task-clone-off', function (array $fixture, TestLocalStorage $storage): void {
			$fixture['appConfig']->setAppValue('nddownloader_qbit', 'direct_local_import', 'no');
			$this->assertStreamedImport($fixture, $storage);
		});
	}

	public function testDirectImportRespectsTheUserQuota(): void {
		$this->withLocalStorage('task-clone-quota', function (array $fixture, TestLocalStorage $storage): void {
			$storage->quota = 100;
			Folder::$freeSpace = 7;
			$this->writeSource($fixture, 'file.bin', 'too large');
			$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
				$this->taskFile($fixture, 'file.bin', 9),
			], 'file.bin'));
			assert($result['synced'] === false);
			assert($result['error'] === 'quota_exceeded');
			assert($fixture['userRoot']->getChildren() === [], 'No partial file may remain');
			assert($storage->updated === []);
		});
	}

	public function testDirectImportNeedsNoFreeDiskSpaceWithoutAQuota(): void {
		foreach ([null, -3] as $quota) {
			$this->withLocalStorage('task-clone-full-disk', function (array $fixture, TestLocalStorage $storage) use ($quota): void {
				$storage->quota = $quota;
				Folder::$freeSpace = 0;
				$this->writeSource($fixture, 'file.bin', 'content');
				$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
					$this->taskFile($fixture, 'file.bin', 7),
				], 'file.bin'));
				assert($result['synced'] === true, $result['message'] ?? 'Shared data blocks need no free space');
			});
		}
	}

	/** Nextcloud must refuse the write itself, before any data reaches somebody else's folder. */
	public function testFilesWithoutUpdatePermissionAreNotWrittenDirectly(): void {
		File::$updateable = false;
		try {
			$this->withLocalStorage('task-clone-create-only', $this->assertStreamedImport(...));
		} finally {
			File::$updateable = true;
		}
	}

	public function testStorageWithAccessRulesIsNotWrittenDirectly(): void {
		foreach (['OCA\\GroupFolders\\ACL\\ACLStorageWrapper', 'OCA\\FilesAccessControl\\StorageWrapper'] as $wrapper) {
			$this->withLocalStorage('task-clone-rules', $this->assertStreamedImport(...), [$wrapper]);
		}
	}

	public function testChecksumOfAnIncompletelyReadSourceIsNotRecorded(): void {
		$fixture = $this->createFixture(taskId: 'task-read-error');
		try {
			$content = random_bytes(300000);
			$source = $this->writeSource($fixture, 'file.bin', $content);
			$task = $this->task($fixture, [$this->taskFile($fixture, 'file.bin', strlen($content))], 'file.bin');
			$reports = 0;
			// The first report precedes the file; the second one comes from the first chunk that is hashed.
			$readError = static function () use (&$reports, $source): void {
				if (++$reports === 2) {
					foreach (get_resources('stream') as $stream) {
						if ((stream_get_meta_data($stream)['uri'] ?? '') === $source) {
							fseek($stream, 0, SEEK_END);
						}
					}
				}
			};
			$first = $fixture['service']->syncCompletedTask($fixture['userId'], $task, '', $readError);
			assert($reports >= 2 && $first['synced'] === false);
			assert(array_values($this->manifest($fixture)['files'])[0]['source']['sha256'] === null);

			$second = $fixture['service']->syncCompletedTask($fixture['userId'], $task);
			assert($second['synced'] === true, $second['message'] ?? 'A retry must not depend on the failed read');
			assert($this->vfsFile($fixture['userRoot'], 'file.bin')->getContent() === $content);
		} finally {
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testDirectImportRejectsASourceReplacedAfterPlanning(): void {
		$this->withLocalStorage('task-clone-changed', function (array $fixture): void {
			$source = $this->writeSource($fixture, 'file.bin', 'planned!');
			$replaced = false;
			$fixture['tasks']->onUpdate = static function () use (&$replaced, $source): void {
				if (!$replaced) {
					$replaced = true;
					rename($source, $source . '.old');
					file_put_contents($source, 'replaced');
				}
			};
			$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
				$this->taskFile($fixture, 'file.bin', 8),
			], 'file.bin'));
			assert($replaced);
			assert($result['synced'] === false);
			assert($result['error'] === 'source_changed');
			assert(!$fixture['userRoot']->nodeExists('file.bin'));
		});
	}

	public function testTemporaryFileCreatedRightBeforeAnInterruptionIsReused(): void {
		$fixture = $this->createFixture(taskId: 'task-orphan-1');
		try {
			$this->writeSource($fixture, 'file.bin', 'content');
			$task = $this->task($fixture, [$this->taskFile($fixture, 'file.bin', 7)], 'file.bin');
			Folder::$afterNewFile = static function (): void {
				throw new RuntimeException('Simulated interruption before the file ID is recorded');
			};
			assert($fixture['service']->syncCompletedTask($fixture['userId'], $task)['synced'] === false);
			assert(count($fixture['userRoot']->getChildren()) === 1, 'The interruption leaves a temporary file');
			assert($fixture['service']->syncCompletedTask($fixture['userId'], $task)['synced'] === true);
			assert(array_keys($fixture['userRoot']->getChildren()) === ['file.bin'], 'No orphan may remain');
			assert($this->vfsFile($fixture['userRoot'], 'file.bin')->getContent() === 'content');
		} finally {
			Folder::$afterNewFile = null;
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testForeignFileWithTheTemporaryNameIsNeverOverwritten(): void {
		$fixture = $this->createFixture(taskId: 'task-foreign-temp');
		try {
			$this->writeSource($fixture, 'file.bin', 'content');
			$task = $this->task($fixture, [$this->taskFile($fixture, 'file.bin', 7)], 'file.bin');
			Folder::$afterNewFile = static function (): void {
				throw new RuntimeException('Simulated interruption before the file ID is recorded');
			};
			assert($fixture['service']->syncCompletedTask($fixture['userId'], $task)['synced'] === false);
			$foreign = array_values($fixture['userRoot']->getChildren())[0];
			assert($foreign instanceof File);
			$this->putVfsFile($foreign, 'user data');
			assert($fixture['service']->syncCompletedTask($fixture['userId'], $task)['synced'] === true);
			assert($foreign->getContent() === 'user data');
			assert($this->vfsFile($fixture['userRoot'], 'file.bin')->getContent() === 'content');
		} finally {
			Folder::$afterNewFile = null;
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testRetryDoesNotCountItsOwnTemporaryFileAgainstTheQuota(): void {
		$this->withLocalStorage('task-clone-quota-retry', function (array $fixture, TestLocalStorage $storage): void {
			$storage->quota = 7;
			$this->writeSource($fixture, 'file.bin', 'content');
			$task = $this->task($fixture, [$this->taskFile($fixture, 'file.bin', 7)], 'file.bin');
			$interrupted = false;
			$fixture['tasks']->onUpdate = static function (string $taskId, array $fields) use (&$interrupted): void {
				if (!$interrupted && str_contains($fields['import_manifest'] ?? '', '"status":"written"')) {
					$interrupted = true;
					Folder::$freeSpace = 0;
					throw new RuntimeException('Simulated interruption');
				}
			};
			assert($fixture['service']->syncCompletedTask($fixture['userId'], $task)['synced'] === false && $interrupted);
			$second = $fixture['service']->syncCompletedTask($fixture['userId'], $task);
			assert($second['synced'] === true, $second['message'] ?? 'Retry should succeed');
		});
	}

	public function testSourceChangedWhileCopyingIsNotImported(): void {
		$fixture = $this->createFixture(taskId: 'task-changed-while-copying');
		try {
			$source = $this->writeSource($fixture, 'file.bin', 'planned');
			File::$duringWrite = static function () use ($source): void {
				file_put_contents($source, ' and extended', FILE_APPEND);
			};
			$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
				$this->taskFile($fixture, 'file.bin', 7),
			], 'file.bin'));
			assert($result['synced'] === false);
			assert($result['error'] === 'source_changed');
			assert($fixture['userRoot']->getChildren() === []);
		} finally {
			File::$duringWrite = null;
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testDirectImportResumesAfterEveryInterruption(): void {
		foreach (['writing', 'written', 'imported'] as $status) {
			$this->withLocalStorage('task-clone-resume-' . $status, function (array $fixture) use ($status): void {
				$this->writeSource($fixture, 'pack/a.bin', 'first file');
				$this->writeSource($fixture, 'pack/b.bin', 'second file');
				$task = $this->task($fixture, [
					$this->taskFile($fixture, 'pack/a.bin', 10), $this->taskFile($fixture, 'pack/b.bin', 11),
				], 'pack');
				$interrupted = false;
				$fixture['tasks']->onUpdate = static function (string $taskId, array $fields) use (&$interrupted, $status): void {
					$files = array_values(json_decode($fields['import_manifest'] ?? '{"files":[]}', true)['files']);
					if (!$interrupted && ($files[1]['status'] ?? '') === $status) {
						$interrupted = true;
						throw new RuntimeException('Simulated interruption');
					}
				};
				$first = $fixture['service']->syncCompletedTask($fixture['userId'], $task);
				assert($interrupted && $first['synced'] === false);
				$second = $fixture['service']->syncCompletedTask($fixture['userId'], $task);
				assert($second['synced'] === true, $status . ': ' . ($second['message'] ?? 'retry should succeed'));
				assert($this->vfsFile($fixture['userRoot'], 'pack/a.bin')->getContent() === 'first file');
				assert($this->vfsFile($fixture['userRoot'], 'pack/b.bin')->getContent() === 'second file');
				$folder = $fixture['userRoot']->get('pack');
				assert($folder instanceof Folder && count($folder->getChildren()) === 2, 'No temporary file may remain');
			});
		}
	}

	public function testStreamedImportReportsProgressDuringEveryLongStep(): void {
		$fixture = $this->createFixture(taskId: 'task-keepalive-1');
		try {
			$size = 1000000;
			$this->writeSource($fixture, 'file.bin', random_bytes($size));
			$reports = ['hashing' => 0, 'copying' => 0, 'verifying' => 0];
			$step = 'hashing';
			$fixture['tasks']->onUpdate = static function (string $taskId, array $fields) use (&$step): void {
				$entry = array_values(json_decode($fields['import_manifest'] ?? '{"files":[]}', true)['files'])[0] ?? [];
				if ($step === 'hashing' && ($entry['source']['sha256'] ?? null) !== null) {
					$step = 'copying';
				}
			};
			$file = null;
			$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, [
				$this->taskFile($fixture, 'file.bin', $size),
			], 'file.bin'), '', function () use (&$reports, &$step, &$file, $fixture, $size): void {
				$file ??= array_values($fixture['userRoot']->getChildren())[0] ?? null;
				if ($step === 'copying' && $file?->getSize() === $size) {
					$step = 'verifying';
				}
				$reports[$step]++;
			});
			assert($result['synced'] === true, $result['message'] ?? 'Import should succeed');
			foreach ($reports as $name => $count) {
				assert($count >= 10, 'Only ' . $count . ' progress reports while ' . $name);
			}
		} finally {
			$this->removeDirRecursive($fixture['tempDir']);
		}
	}

	public function testDirectImportReportsProgressForEveryFile(): void {
		$this->withLocalStorage('task-keepalive-direct', function (array $fixture): void {
			$files = [];
			for ($i = 0; $i < 5; $i++) {
				$this->writeSource($fixture, 'pack/' . $i, 'x');
				$files[] = $this->taskFile($fixture, 'pack/' . $i, 1);
			}
			$reports = 0;
			$result = $fixture['service']->syncCompletedTask($fixture['userId'], $this->task($fixture, $files, 'pack'), '',
				static function () use (&$reports): void {
					$reports++;
				});
			assert($result['synced'] === true);
			assert($reports >= 5);
		});
	}
}
