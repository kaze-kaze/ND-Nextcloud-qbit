<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Downloader;

use InvalidArgumentException;
use OCA\NdDownloaderQbit\Service\DownloaderConfig;
use OCP\Http\Client\IClientService;
use OCP\ITempManager;
use RuntimeException;

final class QbittorrentClient extends AbstractDownloaderClient {
	private const MINIMUM_CLIENT_MAJOR_VERSION = 5;
	private const MINIMUM_CLIENT_MINOR_VERSION = 2;
	private const MAX_ETA = 8640000;
	private const PAUSED_STATES = ['pausedDL', 'pausedUP', 'stoppedDL', 'stoppedUP'];

	private ?string $sessionCookie = null;
	private ?string $sessionEndpoint = null;

	public function __construct(IClientService $clientService, DownloaderConfig $config, ITempManager $tempManager) {
		parent::__construct($clientService, $config, $tempManager);
	}

	public function getId(): string {
		return 'qbittorrent';
	}

	public function testConnection(): array {
		$clientResponse = $this->apiRequest('GET', 'app/version');
		$this->expectSuccess($clientResponse, 'qBittorrent client version check');
		$clientVersion = trim($clientResponse['body']);
		if ($clientVersion === '' || strlen($clientVersion) > 128) {
			throw new RuntimeException('qBittorrent returned an invalid version');
		}
		// The supported batch includeFiles and API-key/SID authentication contract requires qBittorrent 5.2+.
		if (!preg_match('/^v?(\d+)\.(\d+)(?:\.\d+)?(?:[-+][0-9A-Za-z.-]+)?$/D', $clientVersion, $versionParts)
			|| (int)$versionParts[1] < self::MINIMUM_CLIENT_MAJOR_VERSION
			|| ((int)$versionParts[1] === self::MINIMUM_CLIENT_MAJOR_VERSION && (int)$versionParts[2] < self::MINIMUM_CLIENT_MINOR_VERSION)) {
			throw new RuntimeException('qBittorrent 5.2 or newer is required');
		}
		$apiResponse = $this->apiRequest('GET', 'app/webapiVersion');
		$this->expectSuccess($apiResponse, 'qBittorrent Web API version check');
		$apiVersion = trim($apiResponse['body']);
		if ($apiVersion === '' || strlen($apiVersion) > 128) {
			throw new RuntimeException('qBittorrent returned an invalid version');
		}
		return ['success' => true, 'version' => $clientVersion, 'webapiVersion' => $apiVersion];
	}

	public function submit(array $input, string $saveDir, string $reference): array {
		$reference = $this->reference($reference);
		$tag = 'nd-' . $reference;
		$kind = (string)($input['kind'] ?? '');
		$metadata = null;
		$source = null;

		// Nothing has been submitted until torrents/add is sent, so every failure here is definite.
		try {
			if ($kind === 'magnet') {
				$source = $input['magnet'] ?? null;
				if (!is_string($source)) {
					throw new InvalidArgumentException('A magnet URI is required');
				}
				$metadata = TorrentInput::parseMagnet($source);
			} elseif ($kind === 'torrent') {
				$base64 = $input['torrent'] ?? null;
				if (!is_string($base64)) {
					throw new InvalidArgumentException('Base64 torrent data is required');
				}
				$metadata = TorrentInput::parseTorrentBase64($base64);
			} elseif ($kind === 'url') {
				$source = $input['url'] ?? null;
				if (!is_string($source) || $source === '' || strlen($source) > 16384 || preg_match('/[\x00-\x20\x7F]/', $source)) {
					throw new InvalidArgumentException('A valid torrent URL is required');
				}
				$parts = parse_url($source);
				if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https', 'magnet'], true)) {
					throw new InvalidArgumentException('qBittorrent accepts magnet or HTTP(S) torrent URLs');
				}
			} else {
				throw new InvalidArgumentException('Unsupported download kind');
			}

			if ($metadata !== null) {
				$this->assertNotDuplicate($metadata['hashes']);
			}
		} catch (InvalidArgumentException|DuplicateDownloadException|DownloaderRejectedException $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw new DownloaderRejectedException('qBittorrent could not be reached; the download was not added', 0, $e);
		}

		if ($kind === 'torrent') {
			$filename = (string)($input['filename'] ?? 'download.torrent');
			$filename = basename(str_replace(chr(92), '/', $filename));
			if ($filename === '' || $filename === '.' || $filename === '..' || preg_match('/[\x00-\x1F\x7F]/', $filename)) {
				$filename = 'download.torrent';
			}
			$tempPath = $this->tempManager->getTemporaryFile('.torrent');
			if ($tempPath === false) {
				throw new DownloaderRejectedException('Unable to prepare the torrent upload');
			}
			$stream = @fopen($tempPath, 'w+b');
			if ($stream === false) {
				@unlink($tempPath);
				throw new DownloaderRejectedException('Unable to prepare the torrent upload');
			}
			try {
				if (fwrite($stream, $metadata['raw']) !== strlen($metadata['raw']) || !rewind($stream)) {
					throw new DownloaderRejectedException('Unable to prepare the torrent upload');
				}
				$options = [
					['name' => 'torrents', 'contents' => $stream, 'filename' => $filename,
						'headers' => ['Content-Type' => 'application/x-bittorrent']],
					['name' => 'savepath', 'contents' => $saveDir],
					['name' => 'tags', 'contents' => $tag],
					['name' => 'stopped', 'contents' => 'false'],
					['name' => 'autoTMM', 'contents' => 'false'],
					['name' => 'useDownloadPath', 'contents' => 'false'],
				];
				$response = $this->apiRequest('POST', 'torrents/add', ['multipart' => $options]);
			} finally {
				if (is_resource($stream)) {
					fclose($stream);
				}
				@unlink($tempPath);
			}
		} else {
			$response = $this->apiRequest('POST', 'torrents/add', ['form_params' => [
				'urls' => $source,
				'savepath' => $saveDir,
				'tags' => $tag,
				'stopped' => 'false',
				'autoTMM' => 'false',
				'useDownloadPath' => 'false',
			]]);
		}

		// A 4xx answer (qBittorrent 5.2 uses 409 when nothing was added) means the request was refused.
		if ($response['status'] >= 400 && $response['status'] < 500) {
			throw new DownloaderRejectedException('qBittorrent rejected the torrent (HTTP ' . $response['status'] . ')');
		}
		$this->expectSuccess($response, 'qBittorrent add torrent');
		$body = trim($response['body']);
		if (strcasecmp($body, 'Fails.') === 0) {
			throw new DownloaderRejectedException('qBittorrent rejected the torrent');
		}
		if ($body === '' || strcasecmp($body, 'Ok.') === 0) {
			return ['backendId' => null, 'reference' => $reference];
		}

		try {
			$result = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new RuntimeException('qBittorrent returned an unrecognized add response', 0, $e);
		}
		if (!is_array($result)) {
			throw new RuntimeException('qBittorrent returned an unrecognized add response');
		}
		if (isset($result['success']) && $result['success'] === false) {
			throw new DownloaderRejectedException('qBittorrent rejected the torrent');
		}

		$addedIds = $result['added_torrent_ids'] ?? [];
		if (is_string($addedIds)) {
			$addedIds = [$addedIds];
		}
		$backendId = null;
		if (is_array($addedIds)) {
			foreach ($addedIds as $candidate) {
				if (is_string($candidate) && preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/iD', $candidate)) {
					$backendId = strtolower($candidate);
					break;
				}
			}
		}
		if ($backendId === null && empty($result['pending_count']) && empty($result['added_torrent_ids'])) {
			throw new RuntimeException('qBittorrent returned no task ID or pending submission');
		}
		return ['backendId' => $backendId, 'reference' => $reference];
	}

	public function fetchTasks(array $backendIds): array {
		$requested = [];
		foreach (array_values(array_unique($backendIds)) as $backendId) {
			if (!is_string($backendId)) {
				throw new InvalidArgumentException('Invalid qBittorrent backend task ID');
			}
			$backendId = $this->id($backendId, '/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/iD');
			$requested[strtolower($backendId)] = true;
		}
		if ($requested === []) {
			return [];
		}

		$hashes = array_keys($requested);
		$response = $this->apiRequest('GET', 'torrents/info?hashes=' . rawurlencode(implode('|', $hashes)) . '&includeFiles=true');
		$items = $this->json($response, 'qBittorrent task list');
		$tasks = [];
		foreach ($items as $item) {
			if (!is_array($item)) {
				continue;
			}
			$backendId = strtolower((string)($item['hash'] ?? ''));
			if (!isset($requested[$backendId])) {
				continue;
			}
			$tasks[$backendId] = $this->normalizeTask($backendId, $item, $this->fileRecords($item));
		}
		return $tasks;
	}

	public function fetchTask(string $backendId): ?array {
		$backendId = $this->id($backendId, '/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/iD');
		return $this->fetchTaskInternal($backendId);
	}

	public function fetchSaveDir(string $backendId): ?string {
		$backendId = strtolower($this->id($backendId, '/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/iD'));
		$items = $this->json($this->apiRequest('GET', 'torrents/info?hashes=' . rawurlencode($backendId)), 'qBittorrent task lookup');
		foreach ($items as $item) {
			if (is_array($item) && strtolower((string)($item['hash'] ?? '')) === $backendId) {
				return is_string($item['save_path'] ?? null) ? $item['save_path'] : null;
			}
		}
		return null;
	}

	public function findSubmission(string $reference): ?array {
		$tag = 'nd-' . $this->reference($reference);
		$response = $this->apiRequest('GET', 'torrents/info?tag=' . rawurlencode($tag));
		$items = $this->json($response, 'qBittorrent task lookup');
		foreach ($items as $item) {
			if (!is_array($item) || !$this->hasTag($item['tags'] ?? '', $tag)) {
				continue;
			}
			$hash = strtolower((string)($item['hash'] ?? ''));
			if (preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/D', $hash)) {
				return $this->fetchTaskInternal($hash);
			}
		}
		return null;
	}

	public function pause(string $backendId): void {
		$this->postTaskAction('torrents/stop', $backendId);
	}

	public function resume(string $backendId): void {
		$this->postTaskAction('torrents/start', $backendId);
	}

	public function remove(string $backendId): void {
		$backendId = $this->id($backendId, '/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/iD');
		$response = $this->apiRequest('POST', 'torrents/delete', ['form_params' => [
			'hashes' => $backendId,
			'deleteFiles' => 'false',
		]]);
		$this->expectSuccess($response, 'qBittorrent remove task');
		$this->assertApiAccepted($response, 'qBittorrent remove task');
	}

	private function fetchTaskInternal(string $backendId): ?array {
		$infoResponse = $this->apiRequest('GET', 'torrents/info?hashes=' . rawurlencode($backendId) . '&includeFiles=true');
		$items = $this->json($infoResponse, 'qBittorrent task lookup');
		$info = null;
		foreach ($items as $item) {
			if (is_array($item) && strtolower((string)($item['hash'] ?? '')) === strtolower($backendId)) {
				$info = $item;
				break;
			}
		}
		if ($info === null) {
			return null;
		}
		return $this->normalizeTask($backendId, $info, $this->fileRecords($info));
	}

	/**
	 * qBittorrent includes the file list only after torrent metadata is known; a magnet
	 * that is still fetching (or was stopped before) metadata legitimately has no files yet.
	 */
	private function fileRecords(array $info): array {
		if (isset($info['files']) && is_array($info['files'])) {
			return $info['files'];
		}
		$state = (string)($info['state'] ?? '');
		if (($info['has_metadata'] ?? null) === false || in_array($state, ['metaDL', 'forcedMetaDL'], true)) {
			return [];
		}
		throw new RuntimeException('qBittorrent did not include requested torrent file details');
	}

	private function normalizeTask(string $backendId, array $info, array $fileRecords): array {
		$rawStatus = (string)($info['state'] ?? 'unknown');
		$saveDir = (string)($info['save_path'] ?? '');
		$name = (string)($info['name'] ?? 'download');
		$files = [];
		$selectedBytes = 0;
		$doneBytes = 0;
		$selectedCount = 0;
		$selectedCompleteCount = 0;

		foreach ($fileRecords as $file) {
			if (!is_array($file)) {
				continue;
			}
			$fileName = (string)($file['name'] ?? $file['path'] ?? '');
			$relativePath = TorrentInput::validateRelativePath($fileName);
			$size = $this->asInteger($file['size'] ?? 0);
			$fileProgress = min(1.0, $this->number($file['progress'] ?? 0));
			$priority = $this->asInteger($file['priority'] ?? 0);
			$selected = $priority > 0;
			$completed = $size === 0 || $fileProgress >= 1.0;

			if ($selected) {
				$selectedCount++;
				$selectedBytes += $size;
				$doneBytes += min($size, (int)floor($size * $fileProgress));
				if ($completed) {
					$selectedCompleteCount++;
				}
			}

			$absolutePath = $this->absolutePath($saveDir, $relativePath);
			$files[] = [
				'path' => $absolutePath,
				'relativePath' => $relativePath,
				'size' => $size,
				'completed' => $completed,
				'selected' => $selected,
			];
		}

		$uploadStates = ['uploading', 'stalledUP', 'queuedUP', 'forcedUP'];
		$completedStates = [...$uploadStates, 'pausedUP', 'stoppedUP'];
		$seeding = in_array($rawStatus, $uploadStates, true);
		$allSelectedComplete = $selectedCount > 0 && $selectedCount === $selectedCompleteCount;
		$downloadComplete = in_array($rawStatus, $completedStates, true) && $allSelectedComplete;
		$status = $this->normalizeState($rawStatus, $downloadComplete);
		$progress = $selectedCount === 0 ? 0.0 : ($selectedBytes > 0 ? min(1.0, $doneBytes / $selectedBytes) : ($downloadComplete ? 1.0 : 0.0));
		$eta = $this->asInteger($info['eta'] ?? 0);
		if ($eta === self::MAX_ETA || $eta === PHP_INT_MAX) {
			$eta = -1;
		}
		$hash = strtolower((string)($info['hash'] ?? $backendId));
		$error = in_array($rawStatus, ['error', 'missingFiles'], true) ? $rawStatus : null;

		return [
			'backendId' => $backendId,
			'name' => $name,
			'status' => $status,
			'downloadComplete' => $downloadComplete,
			'seeding' => $seeding,
			'progress' => $progress,
			'bytesTotal' => $selectedCount > 0 ? $selectedBytes : $this->asInteger($info['size'] ?? 0),
			'bytesDone' => $selectedCount > 0 ? $doneBytes : $this->asInteger($info['completed'] ?? 0),
			'speedBps' => $this->asInteger($info['dlspeed'] ?? 0),
			'uploadSpeedBps' => $this->asInteger($info['upspeed'] ?? 0),
			'etaSec' => $eta === -1 ? -1 : ($eta > 0 ? $eta : null),
			'saveDir' => $saveDir,
			'files' => $files,
			'rawStatus' => $rawStatus,
			'followedBy' => [],
			'infoHash' => preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/D', $hash) ? $hash : null,
			'canPause' => !in_array($rawStatus, self::PAUSED_STATES, true)
				&& !in_array($rawStatus, ['error', 'missingFiles', 'unknown'], true),
			'canResume' => in_array($rawStatus, self::PAUSED_STATES, true),
			'error' => $error,
		];
	}

	private function normalizeState(string $state, bool $downloadComplete): string {
		if (in_array($state, ['checkingDL', 'checkingUP', 'checkingResumeData'], true)) {
			return 'checking';
		}
		if ($state === 'moving') {
			return 'moving';
		}
		if (in_array($state, ['metaDL', 'forcedMetaDL'], true)) {
			return 'metadata';
		}
		if (in_array($state, self::PAUSED_STATES, true)) {
			return 'paused';
		}
		if (str_starts_with($state, 'queued')) {
			return $downloadComplete ? 'completed' : 'queued';
		}
		if (in_array($state, ['uploading', 'stalledUP', 'forcedUP'], true)) {
			return $downloadComplete ? 'completed' : 'downloading';
		}
		if (in_array($state, ['downloading', 'stalledDL', 'forcedDL', 'allocating'], true)) {
			return 'downloading';
		}
		return match ($state) {
			'error', 'missingFiles' => 'error',
			'unknown' => 'offline',
			default => $downloadComplete ? 'completed' : 'offline',
		};
	}

	private function assertNotDuplicate(array $hashes): void {
		foreach ($hashes as $hash) {
			if (!is_string($hash) || !preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/iD', $hash)) {
				continue;
			}
			$response = $this->apiRequest('GET', 'torrents/info?hashes=' . rawurlencode(strtolower($hash)));
			$items = $this->json($response, 'qBittorrent duplicate check');
			foreach ($items as $item) {
				if (is_array($item) && strtolower((string)($item['hash'] ?? '')) === strtolower($hash)) {
					$backendId = strtolower((string)$item['hash']);
					throw new DuplicateDownloadException($backendId);
				}
			}
		}
	}

	private function postTaskAction(string $path, string $backendId): void {
		$backendId = $this->id($backendId, '/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/iD');
		$response = $this->apiRequest('POST', $path, ['form_params' => ['hashes' => $backendId]]);
		$this->expectSuccess($response, 'qBittorrent task action');
		$this->assertApiAccepted($response, 'qBittorrent task action');
	}

	private function assertApiAccepted(array $response, string $operation): void {
		$body = trim($response['body']);
		if (strcasecmp($body, 'Fails.') === 0) {
			throw new RuntimeException($operation . ' was rejected by qBittorrent');
		}
	}

	private function hasTag(mixed $tags, string $expected): bool {
		if (is_array($tags)) {
			return in_array($expected, $tags, true);
		}
		if (!is_string($tags)) {
			return false;
		}
		return in_array($expected, array_map('trim', explode(',', $tags)), true);
	}

	private function apiRequest(string $method, string $path, array $options = [], bool $retrySid = true): array {
		$backend = $this->backendConfig();
		$headers = array_replace($options['headers'] ?? [], $this->sameOriginHeaders());
		$secret = (string)($backend['secret'] ?? '');
		if ($secret !== '') {
			$headers['Authorization'] = 'Bearer ' . $secret;
		} else {
			$this->ensureSid($backend);
			$headers['Cookie'] = $this->sessionCookie;
		}
		$headers['Accept'] = $headers['Accept'] ?? 'application/json, text/plain';
		$options['headers'] = $headers;
		foreach ($options['multipart'] ?? [] as $part) {
			if (is_resource($part['contents'] ?? null) && !rewind($part['contents'])) {
				throw new RuntimeException('Unable to rewind temporary torrent data');
			}
		}
		$response = $this->http($method, $this->apiUrl($path), $options);
		if ($response['status'] === 403 && $secret === '' && $retrySid) {
			$this->sessionCookie = null;
			$this->ensureSid($this->backendConfig());
			return $this->apiRequest($method, $path, $options, false);
		}
		return $response;
	}

	private function ensureSid(array $backend): void {
		$sessionEndpoint = $this->endpoint() . "\0" . (string)($backend['username'] ?? '') . "\0" . hash('sha256', (string)($backend['password'] ?? ''));
		if ($this->sessionCookie !== null && $this->sessionEndpoint === $sessionEndpoint) {
			return;
		}
		$this->sessionCookie = null;
		$username = (string)($backend['username'] ?? '');
		$password = (string)($backend['password'] ?? '');
		if ($username === '' || $password === '') {
			throw new RuntimeException('qBittorrent requires an API key or username and password');
		}
		$response = $this->http('POST', $this->apiUrl('auth/login'), [
			'form_params' => ['username' => $username, 'password' => $password],
			'headers' => array_replace(['Accept' => 'text/plain'], $this->sameOriginHeaders()),
		]);
		// A refused login means no further request was sent, so it is a definite rejection.
		if ($response['status'] < 200 || $response['status'] >= 300) {
			throw new DownloaderRejectedException('qBittorrent login failed with HTTP status ' . $response['status']);
		}
		$cookieHeaders = $response['headers']['set-cookie'] ?? '';
		if (is_array($cookieHeaders)) {
			$cookieHeaders = implode("\n", array_map('strval', $cookieHeaders));
		}
		if (!is_string($cookieHeaders) || !preg_match('/(?:^|[\r\n,]\s*)((?:SID|QBT_SID_[0-9]+)=[^;\s,\x00-\x1F\x7F]+)(?=;|,|\r|\n|$)/', $cookieHeaders, $match)) {
			throw new DownloaderRejectedException('qBittorrent login was rejected; check the username and password');
		}
		$this->sessionCookie = $match[1];
		$this->sessionEndpoint = $sessionEndpoint;
	}

	private function sameOriginHeaders(): array {
		$endpoint = $this->endpoint();
		$parts = parse_url($endpoint);
		if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
			throw new RuntimeException('Invalid qBittorrent endpoint origin');
		}
		$scheme = strtolower((string)$parts['scheme']);
		$host = (string)$parts['host'];
		if (str_contains($host, ':') && !str_starts_with($host, '[')) {
			$host = '[' . $host . ']';
		}
		$origin = $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
		return ['Origin' => $origin, 'Referer' => $origin . '/'];
	}

	private function apiUrl(string $path): string {
		$endpoint = $this->endpoint();
		$endpointPath = (string)(parse_url($endpoint, PHP_URL_PATH) ?? '');
		$apiRoot = str_ends_with(rtrim($endpointPath, '/'), '/api/v2')
			? rtrim($endpoint, '/')
			: rtrim($endpoint, '/') . '/api/v2';
		return $apiRoot . '/' . ltrim($path, '/');
	}
}
