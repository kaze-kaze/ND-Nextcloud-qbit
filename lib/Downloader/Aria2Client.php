<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Downloader;

use InvalidArgumentException;
use OCP\Http\Client\IClientService;
use OCP\ITempManager;
use OCA\NdDownloaderQbit\Service\DownloaderConfig;
use RuntimeException;

final class Aria2Client extends AbstractDownloaderClient {
	public function __construct(IClientService $clientService, DownloaderConfig $config, ITempManager $tempManager) {
		parent::__construct($clientService, $config, $tempManager);
	}

	public function getId(): string {
		return 'aria2';
	}

	public function testConnection(): array {
		$result = $this->rpc('aria2.getVersion');
		if (!is_array($result) || empty($result['version'])) {
			throw new RuntimeException('aria2.getVersion returned no version');
		}
		return ['success' => true, 'version' => (string)$result['version']];
	}

	public function submit(array $input, string $saveDir, string $reference): array {
		$reference = $this->reference($reference);
		$gid = $this->gidForReference($reference);
		$kind = (string)($input['kind'] ?? '');
		$options = ['dir' => $saveDir, 'gid' => $gid];
		if (!empty($input['filename'])) {
			$options['out'] = (string)$input['filename'];
		}

		// Nothing has been submitted until the add call below, so every failure here is definite.
		try {
			if ($kind === 'url') {
				// aria2 has no option to stop HTTP redirects; egress filtering on the aria2 host is
				// the only reliable boundary. Metalink documents would start further downloads of
				// URLs that were never validated, so they are not followed.
				$options['follow-metalink'] = 'false';
				$url = $input['url'] ?? null;
				if (!is_string($url) || $url === '') {
					throw new InvalidArgumentException('A URL is required');
				}
				$method = 'aria2.addUri';
				$params = [[$url], $options];
			} elseif ($kind === 'magnet') {
				$magnet = $input['magnet'] ?? null;
				if (!is_string($magnet)) {
					throw new InvalidArgumentException('A magnet URI is required');
				}
				$metadata = TorrentInput::parseMagnet($magnet);
				TorrentInput::assertAria2Supported($metadata);
				$this->assertNotDuplicate((string)$metadata['v1Hash']);
				$method = 'aria2.addUri';
				$params = [[$magnet], $options];
			} elseif ($kind === 'torrent') {
				$base64 = $input['torrent'] ?? null;
				if (!is_string($base64)) {
					throw new InvalidArgumentException('Base64 torrent data is required');
				}
				$metadata = TorrentInput::parseTorrentBase64($base64);
				TorrentInput::assertAria2Supported($metadata);
				$this->assertNotDuplicate((string)$metadata['v1Hash']);
				$method = 'aria2.addTorrent';
				$params = [$base64, [], $options];
			} else {
				throw new InvalidArgumentException('Unsupported download kind');
			}
		} catch (InvalidArgumentException|DuplicateDownloadException|DownloaderRejectedException $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw new DownloaderRejectedException('aria2 could not be reached; the download was not added', 0, $e);
		}

		$result = $this->rpc($method, $params);
		if (!is_string($result) || strtolower($result) !== $gid) {
			throw new RuntimeException('aria2 did not accept the requested task GID');
		}
		return ['backendId' => $gid, 'reference' => $reference];
	}

	public function fetchTasks(array $backendIds): array {
		$tasks = [];
		foreach (array_values(array_unique($backendIds)) as $backendId) {
			if (!is_string($backendId) || !preg_match('/^[a-f0-9]{16}$/iD', $backendId)) {
				continue;
			}
			$task = $this->fetchTask($backendId);
			if ($task !== null) {
				$tasks[$backendId] = $task;
			}
		}
		return $tasks;
	}

	public function fetchTask(string $backendId): ?array {
		$backendId = $this->id($backendId, '/^[a-f0-9]{16}$/iD');
		try {
			$status = $this->rpc('aria2.tellStatus', [$backendId, [
				'gid', 'status', 'dir', 'totalLength', 'completedLength', 'verifiedLength', 'verifyIntegrityPending',
				'downloadSpeed', 'uploadSpeed', 'files', 'bittorrent', 'seeder', 'infoHash', 'followedBy', 'errorCode', 'errorMessage',
			]]);
		} catch (Aria2RpcException $e) {
			if ($this->isMissingGidError($e)) {
				return null;
			}
			throw $e;
		}
		if (!is_array($status)) {
			throw new RuntimeException('aria2.tellStatus returned an unexpected value');
		}
		return $this->normalizeTask($status);
	}

	public function findSubmission(string $reference): ?array {
		return $this->fetchTask($this->gidForReference($this->reference($reference)));
	}

	public function fetchSaveDir(string $backendId): ?string {
		$backendId = $this->id($backendId, '/^[a-f0-9]{16}$/iD');
		try {
			$status = $this->rpc('aria2.tellStatus', [$backendId, ['gid', 'dir']]);
		} catch (Aria2RpcException $e) {
			if ($this->isMissingGidError($e)) {
				return null;
			}
			throw $e;
		}
		return is_array($status) && is_string($status['dir'] ?? null) ? $status['dir'] : null;
	}

	public function pause(string $backendId): void {
		$backendId = $this->id($backendId, '/^[a-f0-9]{16}$/iD');
		$result = $this->rpc('aria2.pause', [$backendId]);
		if ($result === null) {
			throw new RuntimeException('aria2 did not pause the requested task');
		}
	}

	public function resume(string $backendId): void {
		$backendId = $this->id($backendId, '/^[a-f0-9]{16}$/iD');
		$result = $this->rpc('aria2.unpause', [$backendId]);
		if ($result === null) {
			throw new RuntimeException('aria2 did not resume the requested task');
		}
	}

	public function remove(string $backendId): void {
		$backendId = $this->id($backendId, '/^[a-f0-9]{16}$/iD');
		try {
			$status = $this->rpc('aria2.tellStatus', [$backendId, ['gid', 'status', 'followedBy']]);
		} catch (Aria2RpcException $e) {
			if ($this->isMissingGidError($e)) {
				return;
			}
			throw $e;
		}
		if (!is_array($status) || !is_string($status['status'] ?? null)) {
			throw new RuntimeException('aria2.tellStatus returned an unexpected task state');
		}
		$children = array_values(array_filter(
			array_map('strval', is_array($status['followedBy'] ?? null) ? $status['followedBy'] : []),
			static fn (string $gid): bool => preg_match('/^[a-f0-9]{16}$/iD', $gid) === 1
		));

		$taskState = $status['status'];
		if (in_array($taskState, ['active', 'waiting', 'paused'], true)) {
			try {
				// forceRemove skips slow tracker announcements so the result can be purged right away;
				// with --force-save an unpurged "removed" download would be restored after a restart.
				$this->rpc('aria2.forceRemove', [$backendId]);
			} catch (Aria2RpcException $e) {
				if ($this->isMissingGidError($e)) {
					return;
				}
				throw $e;
			}
			$taskState = $this->waitUntilStopped($backendId);
			if ($taskState === null || !in_array($taskState, ['complete', 'error', 'removed'], true)) {
				// Gone already, or still stopping: the caller sees the task and retries the purge.
				return;
			}
		}

		if (!in_array($taskState, ['complete', 'error', 'removed'], true)) {
			throw new RuntimeException('aria2 task has an unsupported state for removal');
		}
		// Keep the result while a download it started (a magnet's payload) still exists: purging it
		// would drop the only link to that download. The caller removes the child and retries.
		foreach ($children as $child) {
			if ($this->fetchSaveDir($child) !== null) {
				return;
			}
		}

		try {
			$this->rpc('aria2.removeDownloadResult', [$backendId]);
		} catch (Aria2RpcException $e) {
			if (!$this->isMissingGidError($e)) {
				throw $e;
			}
		}
	}

	/** Polls briefly until a removed download has stopped; returns its state, or null when it is gone. */
	private function waitUntilStopped(string $backendId): ?string {
		for ($attempt = 0; $attempt < 10; $attempt++) {
			try {
				$status = $this->rpc('aria2.tellStatus', [$backendId, ['gid', 'status']]);
			} catch (Aria2RpcException $e) {
				if ($this->isMissingGidError($e)) {
					return null;
				}
				throw $e;
			}
			$state = is_array($status) ? (string)($status['status'] ?? '') : '';
			if (!in_array($state, ['active', 'waiting', 'paused'], true)) {
				return $state;
			}
			usleep(200000);
		}
		return 'active';
	}

	private function gidForReference(string $reference): string {
		$hex = strtolower(preg_replace('/[^a-f0-9]/i', '', $reference) ?? '');
		if (strlen($hex) < 16) {
			throw new InvalidArgumentException('Submission reference must contain at least 16 hexadecimal characters for aria2 GID');
		}
		return substr($hex, 0, 16);
	}

	/**
	 * Only active, waiting and paused downloads can conflict with a new torrent. Stopped
	 * results (for example the finished metadata step of a removed magnet task) are history
	 * and must not block adding the same torrent again.
	 */
	private function assertNotDuplicate(string $infoHash): void {
		$keys = ['gid', 'infoHash'];
		$active = $this->rpc('aria2.tellActive', [$keys]);
		$this->throwForDuplicate($active, $infoHash);

		$pageSize = 100;
		$offset = 0;
		do {
			$page = $this->rpc('aria2.tellWaiting', [$offset, $pageSize, $keys]);
			if (!is_array($page)) {
				throw new RuntimeException('aria2.tellWaiting returned an unexpected value');
			}
			$this->throwForDuplicate($page, $infoHash);
			$count = count($page);
			$offset += $count;
		} while ($count === $pageSize);
	}

	private function throwForDuplicate(mixed $tasks, string $infoHash): void {
		if (!is_array($tasks)) {
			throw new RuntimeException('aria2 task listing returned an unexpected value');
		}
		foreach ($tasks as $task) {
			if (!is_array($task) || strtolower((string)($task['infoHash'] ?? '')) !== strtolower($infoHash)) {
				continue;
			}
			$backendId = strtolower((string)($task['gid'] ?? ''));
			if (!preg_match('/^[a-f0-9]{16}$/D', $backendId)) {
				throw new RuntimeException('aria2 returned a matching torrent without a valid GID');
			}
			throw new DuplicateDownloadException($backendId);
		}
	}

	private function rpc(string $method, array $params = []): mixed {
		$endpoint = $this->endpoint();
		$path = (string)(parse_url($endpoint, PHP_URL_PATH) ?? '');
		if (preg_match('~/mdxp/?$~i', $path)) {
			throw new RuntimeException('Native aria2 requires its JSON-RPC endpoint; the legacy /mdxp endpoint is unsupported');
		}
		if (!preg_match('~/jsonrpc/?$~i', $path)) {
			$endpoint .= '/jsonrpc';
		}
		$secret = (string)($this->backendConfig()['secret'] ?? '');
		$rpcParams = $params;
		if ($secret !== '') {
			array_unshift($rpcParams, 'token:' . $secret);
		}
		$body = json_encode([
			'jsonrpc' => '2.0',
			'id' => bin2hex(random_bytes(12)),
			'method' => $method,
			'params' => $rpcParams,
		], JSON_THROW_ON_ERROR);
		$options = [
			'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
			'body' => $body,
		];
		if ($method === 'aria2.addTorrent' && strlen($body) >= 2 * 1024 * 1024) {
			$tempPath = $this->tempManager->getTemporaryFile('.json');
			if ($tempPath === false) {
				throw new DownloaderRejectedException('Unable to prepare the aria2 torrent request');
			}
			$bodyStream = @fopen($tempPath, 'w+b');
			if ($bodyStream === false) {
				@unlink($tempPath);
				throw new DownloaderRejectedException('Unable to prepare the aria2 torrent request');
			}
			try {
				if (fwrite($bodyStream, $body) !== strlen($body) || !rewind($bodyStream)) {
					throw new DownloaderRejectedException('Unable to prepare the aria2 torrent request');
				}
				$options['body'] = $bodyStream;
				$response = $this->http('POST', $endpoint, $options);
			} finally {
				if (is_resource($bodyStream)) {
					fclose($bodyStream);
				}
				@unlink($tempPath);
			}
		} else {
			$response = $this->http('POST', $endpoint, $options);
		}
		try {
			$data = json_decode($response['body'], true, 64, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			if ($response['status'] < 200 || $response['status'] >= 300) {
				throw new RuntimeException('aria2 JSON-RPC request failed with HTTP status ' . $response['status']);
			}
			throw new RuntimeException('aria2 JSON-RPC response returned invalid JSON', 0, $e);
		}
		if (!is_array($data)) {
			if ($response['status'] < 200 || $response['status'] >= 300) {
				throw new RuntimeException('aria2 JSON-RPC request failed with HTTP status ' . $response['status']);
			}
			throw new RuntimeException('aria2 JSON-RPC response returned an unexpected value');
		}
		if (isset($data['error']) && is_array($data['error'])) {
			// aria2 answered and refused the call, so no download was created by it.
			$code = (int)($data['error']['code'] ?? -1);
			$message = (string)($data['error']['message'] ?? 'Unknown aria2 JSON-RPC error');
			if (in_array($code, [1, 2], true) && preg_match('/secret|unauthorized|authentication/i', $message)) {
				throw new DownloaderRejectedException('aria2 authentication failed', 0);
			}
			if ($code === 1) {
				throw new Aria2RpcException($code, $message);
			}
			throw new DownloaderRejectedException('aria2 JSON-RPC error [' . $code . ']: ' . $message, $code);
		}
		if ($response['status'] < 200 || $response['status'] >= 300) {
			throw new RuntimeException('aria2 JSON-RPC request failed with HTTP status ' . $response['status']);
		}
		if (!array_key_exists('result', $data)) {
			throw new RuntimeException('aria2 JSON-RPC response has neither result nor error');
		}
		return $data['result'];
	}

	private function normalizeTask(array $task): array {
		$statusRaw = (string)($task['status'] ?? '');
		$completed = $this->positiveInt($task['completedLength'] ?? 0);
		$total = $this->positiveInt($task['totalLength'] ?? 0);
		$isSeeder = $this->bool($task['seeder'] ?? $task['bittorrent']['seeder'] ?? false);
		$seeding = $statusRaw === 'active' && $isSeeder && $total > 0 && $completed >= $total;
		$verificationPending = $this->bool($task['verifyIntegrityPending'] ?? false);
		$isBitTorrent = isset($task['infoHash']) || isset($task['bittorrent']);
		$downloadComplete = false;
		$followedBy = $task['followedBy'] ?? [];
		if (!is_array($followedBy)) {
			$followedBy = [];
		}
		$followedBy = array_values(array_filter(array_map('strval', $followedBy), static fn (string $gid): bool => preg_match('/^[a-f0-9]{16}$/iD', $gid) === 1));

		if ($verificationPending) {
			$status = 'checking';
		} elseif ($statusRaw === 'active' && $isBitTorrent && empty($task['bittorrent']['info']['name']) && $total === 0) {
			$status = 'metadata';
		} else {
			$status = match ($statusRaw) {
				'active' => $downloadComplete ? 'completed' : 'downloading',
				'waiting' => 'queued',
				'paused' => 'paused',
				'complete' => 'completed',
				'error' => 'error',
				'removed' => 'missing',
				default => 'offline',
			};
		}

		$files = [];
		foreach (($task['files'] ?? []) as $file) {
			if (!is_array($file)) {
				continue;
			}
			$path = (string)($file['path'] ?? '');
			$length = $this->positiveInt($file['length'] ?? 0);
			$done = $this->positiveInt($file['completedLength'] ?? 0);
			$selected = $this->bool($file['selected'] ?? false);
			$files[] = [
				'path' => $path,
				'relativePath' => $path !== '' && str_starts_with($path, rtrim((string)($task['dir'] ?? ''), '/') . '/')
					? substr($path, strlen(rtrim((string)($task['dir'] ?? ''), '/') . '/'))
					: basename($path),
				'size' => $length,
				'completed' => $length === 0 || $done >= $length,
				'selected' => $selected,
			];
		}
		$selectedFiles = array_values(array_filter($files, static fn (array $file): bool => $file['selected']));
		$allSelectedFilesComplete = $selectedFiles !== [] && count(array_filter($selectedFiles, static fn (array $file): bool => $file['completed'])) === count($selectedFiles);
		$downloadComplete = ($statusRaw === 'complete' || $seeding || ($statusRaw === 'paused' && $isSeeder))
			&& $allSelectedFilesComplete && !$verificationPending;
		if ($followedBy !== []) {
			$downloadComplete = false;
			$status = 'metadata';
		} elseif ($downloadComplete && $statusRaw === 'active') {
			$status = 'completed';
		}
		$infoHash = strtolower((string)($task['infoHash'] ?? ''));
		if ($infoHash !== '' && !preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/D', $infoHash)) {
			$infoHash = '';
		}
		$speed = $this->positiveInt($task['downloadSpeed'] ?? 0);
		$uploadSpeed = $this->positiveInt($task['uploadSpeed'] ?? 0);
		return [
			'backendId' => (string)($task['gid'] ?? ''),
			'name' => (string)($task['bittorrent']['info']['name'] ?? ($files[0]['relativePath'] ?? basename((string)($files[0]['path'] ?? 'download')))),
			'status' => $status,
			'downloadComplete' => $downloadComplete,
			'seeding' => $seeding,
			'progress' => $total > 0 ? min(1.0, $completed / $total) : ($downloadComplete ? 1.0 : 0.0),
			'bytesTotal' => $total,
			'bytesDone' => $completed,
			'verifiedLength' => $this->positiveInt($task['verifiedLength'] ?? 0),
			'verifyIntegrityPending' => $verificationPending,
			'speedBps' => $speed,
			'uploadSpeedBps' => $uploadSpeed,
			'etaSec' => $speed > 0 && $total > $completed ? (int)ceil(($total - $completed) / $speed) : null,
			'saveDir' => (string)($task['dir'] ?? ''),
			'files' => $files,
			'rawStatus' => $statusRaw,
			'followedBy' => $followedBy,
			'infoHash' => $infoHash !== '' ? $infoHash : null,
			'canPause' => $statusRaw === 'active' || $statusRaw === 'waiting',
			'canResume' => $statusRaw === 'paused',
			'error' => $statusRaw === 'error' ? (string)($task['errorMessage'] ?? '') : null,
		];
	}

	private function isMissingGidError(Aria2RpcException $exception): bool {
		return $exception->getRpcCode() === 1
			&& preg_match('/\bGID(?:#|\s)[a-f0-9]{16}\b.*\bnot found\b/i', $exception->getMessage()) === 1;
	}
}

final class Aria2RpcException extends DownloaderRejectedException {
	public function __construct(private int $rpcCode, string $message) {
		parent::__construct($message, $rpcCode);
	}

	public function getRpcCode(): int {
		return $this->rpcCode;
	}
}
