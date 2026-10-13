<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Tests\Unit;

use InvalidArgumentException;
use OCA\NdDownloaderQbit\Service\StorageSyncService;
use OCA\NdDownloaderQbit\Service\DownloaderConfig;
use OCA\NdDownloaderQbit\Tests\Support\InMemoryConfig;
use OCA\NdDownloaderQbit\Tests\Support\InMemoryCrypto;
use OCA\NdDownloaderQbit\Tests\Support\InMemoryTaskOwnershipService;
use OCA\NdDownloaderQbit\Tests\Support\TestLogger;
use OCP\Files\IRootFolder;

class StorageSyncServiceTest {
    private function createService(): StorageSyncService {
        $rootFolder = new class implements IRootFolder {
            public function getUserFolder(string $userId): \OCP\Files\Folder {
                return new \OCP\Files\Folder();
            }
        };

        $logger = new TestLogger();
        $config = new DownloaderConfig(new InMemoryConfig(), new InMemoryCrypto());
        $taskOwnership = new InMemoryTaskOwnershipService();

        return new StorageSyncService($rootFolder, $logger, $config, $taskOwnership);
    }

    public function testSanitizesValidTargetFolder(): void {
        $service = $this->createService();
        assert($service->sanitizeTargetFolder('Downloads') === 'Downloads');
        assert($service->sanitizeTargetFolder('Movies/Action') === 'Movies/Action');
        assert($service->sanitizeTargetFolder('documents/work/2026') === 'documents/work/2026');
        assert($service->sanitizeTargetFolder('') === '');
        assert($service->sanitizeTargetFolder(null) === '');
    }

    public function testRejectsPathTraversalInTargetFolder(): void {
        $service = $this->createService();

        $traversals = [
            '../etc',
            'Downloads/../../secret',
            'a/b/../../../root',
            '..',
        ];

        foreach ($traversals as $badPath) {
            try {
                $service->sanitizeTargetFolder($badPath);
                throw new \Exception("Expected traversal rejection for {$badPath}");
            } catch (InvalidArgumentException $e) {
                assert(str_contains($e->getMessage(), 'path traversal'));
            }
        }
    }

    public function testRejectsNullBytesInTargetFolder(): void {
        $service = $this->createService();
        try {
            $service->sanitizeTargetFolder("Downloads\0/secret");
            throw new \Exception('Expected null byte rejection');
        } catch (InvalidArgumentException $e) {
            assert(str_contains($e->getMessage(), 'null byte'));
        }
    }

    public function testSanitizesBaseFilename(): void {
        $service = $this->createService();
        assert($service->sanitizeFileName('ubuntu-24.04.iso') === 'ubuntu-24.04.iso');
        assert($service->sanitizeFileName('../../passwd') === 'passwd');
        assert($service->sanitizeFileName("test\0file.txt") === 'testfile.txt');
        assert(str_starts_with($service->sanitizeFileName(''), 'download_'));
    }
}
