<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Downloader;

interface DownloaderInterface {
	public function getId(): string;

	public function testConnection(): array;

	/**
	 * @return array{backendId: ?string, reference: string}
	 */
	public function submit(array $input, string $saveDir, string $reference): array;

	/**
	 * @param string[] $backendIds
	 * @return array<string, array>
	 */
	public function fetchTasks(array $backendIds): array;

	public function fetchTask(string $backendId): ?array;

	public function findSubmission(string $reference): ?array;

	public function pause(string $backendId): void;

	public function resume(string $backendId): void;

	public function remove(string $backendId): void;
}
