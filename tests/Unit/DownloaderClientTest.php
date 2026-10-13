<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Tests\Unit;

use InvalidArgumentException;
use OCA\NdDownloaderQbit\Downloader\Aria2Client;
use OCA\NdDownloaderQbit\Downloader\DownloaderRejectedException;
use OCA\NdDownloaderQbit\Downloader\DuplicateDownloadException;
use OCA\NdDownloaderQbit\Downloader\QbittorrentClient;
use OCA\NdDownloaderQbit\Downloader\TorrentInput;
use OCA\NdDownloaderQbit\Service\DownloaderConfig;
use OCA\NdDownloaderQbit\Tests\Support\TestTempManager;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\Security\ICrypto;
use RuntimeException;

class DownloaderClientTest {
	public function testQbittorrentBearerConnectionUsesBothVersionEndpoints(): void {
		$client = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => 'v5.2.4', 'headers' => []],
			['status' => 200, 'body' => '2.15.1', 'headers' => []],
		]);
		$downloader = $this->qbittorrent($client, ['secret' => 'api-key']);

		$result = $downloader->testConnection();

		assert($result === ['success' => true, 'version' => 'v5.2.4', 'webapiVersion' => '2.15.1']);
		assert(count($client->requests) === 2);
		foreach ($client->requests as $request) {
			assert(($request['options']['headers']['Authorization'] ?? '') === 'Bearer api-key');
			assert(($request['options']['headers']['Origin'] ?? '') === 'http://qbit.test:8080');
			assert(($request['options']['headers']['Referer'] ?? '') === 'http://qbit.test:8080/');
			assert(($request['options']['allow_redirects'] ?? null) === false);
			assert(($request['options']['http_errors'] ?? null) === false);
		}
		assert(str_ends_with($client->requests[0]['url'], '/api/v2/app/version'));
		assert(str_ends_with($client->requests[1]['url'], '/api/v2/app/webapiVersion'));
	}

	public function testQbittorrentConnectionRequiresVersion52OrNewer(): void {
		$minimumClient = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => 'v5.2.0', 'headers' => []],
			['status' => 200, 'body' => '2.14.1', 'headers' => []],
		]);
		$minimumResult = $this->qbittorrent($minimumClient, ['secret' => 'api-key'])->testConnection();
		assert($minimumResult['success'] === true);
		assert($minimumResult['version'] === 'v5.2.0');
		assert(count($minimumClient->requests) === 2);

		$unsupportedClient = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => 'v5.1.9', 'headers' => []],
		]);
		try {
			$this->qbittorrent($unsupportedClient, ['secret' => 'api-key'])->testConnection();
			throw new \Exception('Expected qBittorrent versions below 5.2 to be rejected');
		} catch (RuntimeException $e) {
			assert(str_contains($e->getMessage(), 'qBittorrent 5.2 or newer is required'));
		}
		assert(count($unsupportedClient->requests) === 1);
	}

	public function testQbittorrentLoginAccepts204AndReusesDynamicQbtSidCookie(): void {
		$client = new DownloaderClientTestHttpClient([
			['status' => 204, 'body' => '', 'headers' => ['Set-Cookie' => 'QBT_SID_8080=REDACTED; Path=/; HttpOnly; SameSite=Lax']],
			['status' => 200, 'body' => 'v5.2.4', 'headers' => []],
			['status' => 200, 'body' => '2.15.1', 'headers' => []],
		]);
		$downloader = $this->qbittorrent($client, ['username' => 'admin', 'password' => 'test-password']);

		$result = $downloader->testConnection();

		assert($result['success'] === true);
		assert(count($client->requests) === 3);
		$login = $client->requests[0];
		assert(str_ends_with($login['url'], '/api/v2/auth/login'));
		assert(($login['options']['headers']['Origin'] ?? '') === 'http://qbit.test:8080');
		assert(($login['options']['headers']['Referer'] ?? '') === 'http://qbit.test:8080/');
		assert(($client->requests[1]['options']['headers']['Cookie'] ?? '') === 'QBT_SID_8080=REDACTED');
		assert(($client->requests[2]['options']['headers']['Cookie'] ?? '') === 'QBT_SID_8080=REDACTED');
		assert(!str_contains(json_encode($result, JSON_THROW_ON_ERROR), 'REDACTED'));
	}

	public function testQbittorrentBatchFetchIncludesFilesAndKeepsOnlySelectedFileTotals(): void {
		$hash = str_repeat('a', 40);
		$client = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => json_encode([[
				'hash' => $hash,
				'name' => 'Example torrent',
				'save_path' => '/downloads/task-source',
				'content_path' => '/downloads/task-source/Example torrent',
				'state' => 'downloading',
				'size' => '150',
				'completed' => '70',
				'dlspeed' => '9',
				'upspeed' => 0,
				'eta' => '12',
				'tags' => 'nd-ref',
				'files' => [
					['name' => 'Example torrent/selected.bin', 'size' => '100', 'progress' => 0.7, 'priority' => '1'],
					['name' => 'Example torrent/skipped.bin', 'size' => 50, 'progress' => 0, 'priority' => '0'],
				],
			]], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		$downloader = $this->qbittorrent($client, ['secret' => 'api-key']);

		$tasks = $downloader->fetchTasks([$hash]);

		assert(count($client->requests) === 1);
		assert(str_contains($client->requests[0]['url'], 'includeFiles=true'));
		assert(isset($tasks[$hash]));
		assert($tasks[$hash]['files'][0]['path'] === '/downloads/task-source/Example torrent/selected.bin');
		assert($tasks[$hash]['files'][1]['path'] === '/downloads/task-source/Example torrent/skipped.bin');
		assert($tasks[$hash]['bytesTotal'] === 100);
		assert($tasks[$hash]['bytesDone'] === 70);
		assert($tasks[$hash]['etaSec'] === 12);
		assert($tasks[$hash]['files'][0]['selected'] === true);
		assert($tasks[$hash]['files'][1]['selected'] === false);
	}

	public function testQbittorrentStoppedUploadIsCompleteAndUnknownEtaIsNormalized(): void {
		$hash = str_repeat('c', 40);
		$client = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => json_encode([[
				'hash' => $hash,
				'name' => 'Stopped torrent',
				'save_path' => '/downloads/task-source',
				'state' => 'stoppedUP',
				'size' => '30',
				'completed' => '10',
				'dlspeed' => 0,
				'upspeed' => 0,
				'eta' => '8640000',
				'files' => [
					['name' => 'Stopped torrent/selected.bin', 'size' => 10, 'progress' => 1, 'priority' => 1],
					['name' => 'Stopped torrent/skipped.bin', 'size' => 20, 'progress' => 0, 'priority' => 0],
				],
			]], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		$downloader = $this->qbittorrent($client, ['secret' => 'api-key']);

		$tasks = $downloader->fetchTasks([$hash]);
		$task = $tasks[$hash];

		assert($task['status'] === 'paused');
		assert($task['downloadComplete'] === true);
		assert($task['seeding'] === false);
		assert((float)$task['progress'] === 1.0);
		assert($task['bytesTotal'] === 10);
		assert($task['bytesDone'] === 10);
		assert($task['etaSec'] === -1);
		assert($task['canPause'] === false);
		assert($task['canResume'] === true);
	}

	public function testQbittorrentNativePausedAndMetadataStates(): void {
		$hashes = [
			'stoppedDL' => str_repeat('1', 40),
			'pausedDL' => str_repeat('2', 40),
			'pausedUP' => str_repeat('3', 40),
			'forcedMetaDL' => str_repeat('4', 40),
		];
		$items = [];
		foreach ($hashes as $state => $hash) {
			$complete = $state === 'pausedUP';
			$items[] = [
				'hash' => $hash,
				'name' => $state . ' torrent',
				'save_path' => '/downloads/task-source',
				'state' => $state,
				'eta' => '8640000',
				'files' => [[
					'name' => $state . ' torrent/file.bin',
					'size' => 10,
					'progress' => $complete ? 1 : 0.4,
					'priority' => 1,
				]],
			];
		}
		$client = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => json_encode($items, JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		$tasks = $this->qbittorrent($client, ['secret' => 'api-key'])->fetchTasks(array_values($hashes));

		foreach (['stoppedDL', 'pausedDL', 'pausedUP'] as $state) {
			$task = $tasks[$hashes[$state]];
			assert($task['status'] === 'paused');
			assert($task['canPause'] === false);
			assert($task['canResume'] === true);
			assert($task['etaSec'] === -1);
		}
		assert($tasks[$hashes['stoppedDL']]['downloadComplete'] === false);
		assert($tasks[$hashes['stoppedDL']]['seeding'] === false);
		assert($tasks[$hashes['pausedDL']]['downloadComplete'] === false);
		assert($tasks[$hashes['pausedUP']]['downloadComplete'] === true);
		assert($tasks[$hashes['pausedUP']]['seeding'] === false);
		assert($tasks[$hashes['forcedMetaDL']]['status'] === 'metadata');
		assert($tasks[$hashes['forcedMetaDL']]['downloadComplete'] === false);
		assert($tasks[$hashes['forcedMetaDL']]['canResume'] === false);
	}

	public function testQbittorrentAddAccepts204AndDisablesAutoManagement(): void {
		$magnet = 'magnet:?xt=urn:btih:' . str_repeat('b', 40);
		$client = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => '[]', 'headers' => []],
			['status' => 204, 'body' => '', 'headers' => []],
		]);
		$downloader = $this->qbittorrent($client, ['secret' => 'api-key']);

		$result = $downloader->submit(['kind' => 'magnet', 'magnet' => $magnet], '/downloads/user-task', str_repeat('c', 32));

		assert($result === ['backendId' => null, 'reference' => str_repeat('c', 32)]);
		$add = $client->requests[1];
		$form = $add['options']['form_params'];
		assert(($form['stopped'] ?? null) === 'false');
		assert(($form['autoTMM'] ?? null) === 'false');
		assert(($form['useDownloadPath'] ?? null) === 'false');
		assert(($form['savepath'] ?? null) === '/downloads/user-task');
		assert(($form['tags'] ?? null) === 'nd-' . str_repeat('c', 32));
	}

	public function testQbittorrentTorrentMultipartUsesManagedFileAndRewindsOnSidRetry(): void {
		$http = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => 'Ok.', 'headers' => ['Set-Cookie' => 'SID=FIRST; Path=/']],
			['status' => 200, 'body' => '[]', 'headers' => []],
			['status' => 403, 'body' => '', 'headers' => []],
			['status' => 200, 'body' => 'Ok.', 'headers' => ['Set-Cookie' => 'SID=SECOND; Path=/']],
			['status' => 200, 'body' => 'Ok.', 'headers' => []],
		]);
		$tempManager = new TestTempManager();
		$torrent = 'd4:infod6:lengthi10e4:name4:test12:piece lengthi16384e6:pieces20:' . str_repeat("\0", 20) . 'ee';
		$client = $this->qbittorrent($http, ['username' => 'admin', 'password' => 'test-password'], $tempManager);

		$client->submit(['kind' => 'torrent', 'torrent' => base64_encode($torrent), 'filename' => 'test.torrent'],
			'/downloads/user-task', str_repeat('c', 32));

		$add = $http->requests[2];
		$parts = $add['options']['multipart'];
		assert(count($http->multipartObservations) === 2);
		assert($http->multipartObservations[0]['payload'] === $torrent);
		assert($http->multipartObservations[1]['payload'] === $torrent, 'SID retry must rewind the upload stream');
		assert(str_starts_with($http->multipartObservations[0]['path'], realpath(sys_get_temp_dir()) . '/nddownloader-test-'));
		assert(!file_exists($http->multipartObservations[0]['path']), 'Torrent upload temporary file must be removed after the request');
		assert($parts[0]['filename'] === 'test.torrent');
		$tempManager->cleanup();
	}

	public function testQbittorrentMultipartTempFileIsRemovedWhenRequestFails(): void {
		$http = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => '[]', 'headers' => []],
			['throw' => new RuntimeException('Simulated request failure')],
		]);
		$tempManager = new TestTempManager();
		$torrent = 'd4:infod6:lengthi10e4:name4:test12:piece lengthi16384e6:pieces20:' . str_repeat("\0", 20) . 'ee';
		try {
			$this->qbittorrent($http, ['secret' => 'api-key'], $tempManager)->submit(
				['kind' => 'torrent', 'torrent' => base64_encode($torrent)], '/downloads/user-task', str_repeat('d', 32)
			);
			throw new \Exception('Expected the torrent request to fail');
		} catch (RuntimeException) {
			// Expected.
		}
		assert(isset($http->multipartObservations[0]['path']));
		assert(!file_exists($http->multipartObservations[0]['path']), 'Torrent upload temporary file must be removed after a failed request');
		$tempManager->cleanup();
	}

	public function testQbittorrentDuplicateCarriesOnlyTheMatchingBackendHash(): void {
		$hash = str_repeat('d', 40);
		$client = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => json_encode([['hash' => $hash]], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		$downloader = $this->qbittorrent($client, ['secret' => 'api-key']);

		try {
			$downloader->submit(['kind' => 'magnet', 'magnet' => 'magnet:?xt=urn:btih:' . $hash], '/downloads/user-task', str_repeat('e', 32));
			throw new \Exception('Expected duplicate torrent to be rejected');
		} catch (DuplicateDownloadException $e) {
			assert($e->getBackendId() === $hash);
		}
		assert(count($client->requests) === 1);
	}

	public function testAria2HttpSubmissionDisablesMetalinkFollowingWithoutTorrentLookup(): void {
		$reference = str_repeat('a', 32);
		$gid = substr($reference, 0, 16);
		$client = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => json_encode(['result' => $gid], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		$downloader = $this->aria2($client);

		$result = $downloader->submit(['kind' => 'url', 'url' => 'https://downloads.test/file.bin'], '/downloads/user-task', $reference);

		assert($result === ['backendId' => $gid, 'reference' => $reference]);
		assert(count($client->requests) === 1);
		$rpc = json_decode($client->requests[0]['options']['body'], true, 32, JSON_THROW_ON_ERROR);
		assert($rpc['method'] === 'aria2.addUri');
		assert(($rpc['params'][2]['follow-metalink'] ?? null) === 'false');
		// aria2 silently ignores unknown options, so no fake redirect "protection" may be sent.
		assert(!array_key_exists('max-http-redirections', $rpc['params'][2]));
		assert(!str_contains($client->requests[0]['url'], '/mdxp'));
	}

	public function testLargeAria2TorrentRequestsUseManagedStorageAndCleanUpOnFailure(): void {
		foreach ([false, true] as $fail) {
			$http = new DownloaderClientTestHttpClient([$fail
				? ['throw' => new RuntimeException('Simulated request failure')]
				: ['status' => 200, 'body' => '{"result":"accepted"}', 'headers' => []]]);
			$downloader = $this->aria2($http);
			$rpc = new \ReflectionMethod($downloader, 'rpc');
			$metadata = str_repeat('a', 2 * 1024 * 1024 + 32);
			$failed = false;
			try {
				$result = $rpc->invoke($downloader, 'aria2.addTorrent', [$metadata]);
				assert($result === 'accepted');
			} catch (RuntimeException) {
				$failed = true;
			}
			assert($failed === $fail);
			assert(count($http->bodyObservations) === 1);
			$observed = $http->bodyObservations[0];
			assert(json_decode($observed['payload'], true)['params'][1] === $metadata);
			assert(!str_starts_with($observed['path'], 'php://'));
			assert(!file_exists($observed['path']));
		}
	}

	public function testAria2PausedSeederRemainsImportableButVerificationBlocksImport(): void {
		$task = [
			'gid' => '1234567890abcdef', 'status' => 'paused', 'seeder' => 'true',
			'totalLength' => '26', 'completedLength' => '26', 'dir' => '/downloads/task',
			'files' => [['path' => '/downloads/task/file.txt', 'length' => '26',
				'completedLength' => '26', 'selected' => 'true']],
		];
		$responses = [];
		foreach ([false, true] as $checking) {
			$responses[] = ['status' => 200, 'body' => json_encode(['result' =>
				array_replace($task, ['verifyIntegrityPending' => $checking])], JSON_THROW_ON_ERROR), 'headers' => []];
		}
		$client = $this->aria2(new DownloaderClientTestHttpClient($responses));
		$paused = $client->fetchTask($task['gid']);
		assert($paused['status'] === 'paused' && $paused['downloadComplete'] === true);
		assert($paused['canResume'] === true && $paused['seeding'] === false);
		$checking = $client->fetchTask($task['gid']);
		assert($checking['status'] === 'checking' && $checking['downloadComplete'] === false);
	}

	public function testAria2DuplicateDetectionThrowsBackendGid(): void {
		$hash = str_repeat('f', 40);
		$gid = '1234567890abcdef';
		$client = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => json_encode(['result' => [['gid' => $gid, 'infoHash' => $hash]]], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		$downloader = $this->aria2($client);

		try {
			$downloader->submit(['kind' => 'magnet', 'magnet' => 'magnet:?xt=urn:btih:' . $hash], '/downloads/user-task', str_repeat('1', 32));
			throw new \Exception('Expected duplicate torrent to be rejected');
		} catch (DuplicateDownloadException $e) {
			assert($e->getBackendId() === $gid);
		}
		assert(count($client->requests) === 1);
		$rpc = json_decode($client->requests[0]['options']['body'], true, 32, JSON_THROW_ON_ERROR);
		assert($rpc['method'] === 'aria2.tellActive');
	}

	public function testAria2DoesNotTreatAuthenticationCodeOneAsMissingTask(): void {
		$client = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => json_encode(['error' => ['code' => 1, 'message' => 'Unauthorized: secret mismatch']], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		$downloader = $this->aria2($client);

		try {
			$downloader->fetchTask('1234567890abcdef');
			throw new \Exception('Expected aria2 authentication error');
		} catch (RuntimeException $e) {
			assert(str_contains($e->getMessage(), 'authentication failed'));
		}
	}

	public function testAria2MissingTaskInHttp400RpcErrorIsReportedAsMissing(): void {
		$gid = '1234567890abcdef';
		$client = new DownloaderClientTestHttpClient([
			['status' => 400, 'body' => json_encode([
				'jsonrpc' => '2.0',
				'id' => 'test',
				'error' => ['code' => 1, 'message' => 'GID#' . $gid . ' not found'],
			], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		$downloader = $this->aria2($client);

		assert($downloader->fetchTask($gid) === null);
		assert(count($client->requests) === 1);
	}

	public function testAria2RemoveAcceptsOnlyExplicitHttp400MissingGid(): void {
		$gid = '1234567890abcdef';
		$client = new DownloaderClientTestHttpClient([
			['status' => 400, 'body' => json_encode([
				'jsonrpc' => '2.0',
				'id' => 'test',
				'error' => ['code' => 1, 'message' => 'GID#' . $gid . ' not found'],
			], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		$downloader = $this->aria2($client);

		$downloader->remove($gid);
		assert(count($client->requests) === 1);
		$rpc = json_decode($client->requests[0]['options']['body'], true, 32, JSON_THROW_ON_ERROR);
		assert($rpc['method'] === 'aria2.tellStatus');
	}

	public function testAria2RemovalSelectsRpcByTaskState(): void {
		$states = ['complete', 'error', 'removed', 'active', 'waiting', 'paused'];
		$responses = [];
		$expectedMethods = [];
		foreach ($states as $index => $state) {
			$gid = sprintf('%016x', $index + 1);
			$responses[] = ['status' => 200, 'body' => json_encode([
				'result' => ['gid' => $gid, 'status' => $state],
			], JSON_THROW_ON_ERROR), 'headers' => []];
			$expectedMethods[] = 'aria2.tellStatus';
			if (in_array($state, ['active', 'waiting', 'paused'], true)) {
				// Running downloads are force-removed and their result purged in the same call, so
				// --force-save cannot restore them after a restart.
				$responses[] = ['status' => 200, 'body' => json_encode(['result' => $gid], JSON_THROW_ON_ERROR), 'headers' => []];
				$responses[] = ['status' => 200, 'body' => json_encode([
					'result' => ['gid' => $gid, 'status' => 'removed'],
				], JSON_THROW_ON_ERROR), 'headers' => []];
				$expectedMethods[] = 'aria2.forceRemove';
				$expectedMethods[] = 'aria2.tellStatus';
			}
			$responses[] = ['status' => 200, 'body' => json_encode(['result' => 'OK'], JSON_THROW_ON_ERROR), 'headers' => []];
			$expectedMethods[] = 'aria2.removeDownloadResult';
		}
		$client = new DownloaderClientTestHttpClient($responses);
		$downloader = $this->aria2($client);

		foreach ($states as $index => $_state) {
			$downloader->remove(sprintf('%016x', $index + 1));
		}

		$actualMethods = [];
		foreach ($client->requests as $request) {
			$rpc = json_decode($request['options']['body'], true, 32, JSON_THROW_ON_ERROR);
			$actualMethods[] = $rpc['method'];
		}
		assert($actualMethods === $expectedMethods);
	}

	public function testAria2KeepsAParentResultWhileItsPayloadStillExists(): void {
		$parent = '1111111111111111';
		$child = '2222222222222222';
		$missing = json_encode(['jsonrpc' => '2.0', 'id' => 'x', 'error' => ['code' => 1, 'message' => 'GID#' . $child . ' not found']], JSON_THROW_ON_ERROR);
		$client = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => json_encode(['result' => ['gid' => $parent, 'status' => 'complete', 'followedBy' => [$child]]], JSON_THROW_ON_ERROR), 'headers' => []],
			['status' => 200, 'body' => json_encode(['result' => ['gid' => $child, 'dir' => '/downloads/task']], JSON_THROW_ON_ERROR), 'headers' => []],
			// Second attempt, after the payload was removed: now the parent result is purged.
			['status' => 200, 'body' => json_encode(['result' => ['gid' => $parent, 'status' => 'complete', 'followedBy' => [$child]]], JSON_THROW_ON_ERROR), 'headers' => []],
			['status' => 400, 'body' => $missing, 'headers' => []],
			['status' => 200, 'body' => json_encode(['result' => 'OK'], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		$downloader = $this->aria2($client);

		$downloader->remove($parent);
		$downloader->remove($parent);

		$methods = array_map(static fn (array $request): string => json_decode($request['options']['body'], true, 32, JSON_THROW_ON_ERROR)['method'], $client->requests);
		assert($methods === ['aria2.tellStatus', 'aria2.tellStatus', 'aria2.tellStatus', 'aria2.tellStatus', 'aria2.removeDownloadResult']);
	}

	public function testAria2RemovalHandlesSlowStopsAndVanishingTasks(): void {
		$gid = '3333333333333333';
		$active = ['status' => 200, 'body' => json_encode(['result' => ['gid' => $gid, 'status' => 'active']], JSON_THROW_ON_ERROR), 'headers' => []];
		$forced = ['status' => 200, 'body' => json_encode(['result' => $gid], JSON_THROW_ON_ERROR), 'headers' => []];

		// Still active after the polling window: no purge, the caller retries later.
		$slow = new DownloaderClientTestHttpClient(array_merge([$active, $forced], array_fill(0, 10, $active)));
		$this->aria2($slow)->remove($gid);
		$slowMethods = array_map(static fn (array $request): string => json_decode($request['options']['body'], true, 32, JSON_THROW_ON_ERROR)['method'], $slow->requests);
		assert(count($slowMethods) === 12 && !in_array('aria2.removeDownloadResult', $slowMethods, true));

		// Gone while polling: nothing left to purge.
		$gone = new DownloaderClientTestHttpClient([$active, $forced,
			['status' => 400, 'body' => json_encode(['jsonrpc' => '2.0', 'id' => 'x', 'error' => ['code' => 1, 'message' => 'GID#' . $gid . ' not found']], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		$this->aria2($gone)->remove($gid);
		assert(count($gone->requests) === 3);
	}

	public function testTransportErrorsDoNotRevealTheEndpoint(): void {
		foreach ([RuntimeException::class, \UnexpectedValueException::class] as $exceptionClass) {
			$transportError = new $exceptionClass('cURL error 7: Failed to connect to aria2.test port 6800 for http://aria2.test:6800/jsonrpc');
			$client = new DownloaderClientTestHttpClient([['throw' => $transportError]]);

			try {
				$this->aria2($client)->testConnection();
				throw new \Exception('Expected a transport failure');
			} catch (RuntimeException $e) {
				assert($e->getMessage() === 'Unable to communicate with the configured downloader');
				assert($e->getPrevious() === $transportError);
				assert(!str_contains($e->getMessage(), 'aria2.test'));
			}
		}
	}

	public function testSaveDirectoryLookupsSkipFileDetails(): void {
		$aria = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => json_encode(['result' => ['gid' => '4444444444444444', 'dir' => '/downloads/task']], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		assert($this->aria2($aria)->fetchSaveDir('4444444444444444') === '/downloads/task');
		$rpc = json_decode($aria->requests[0]['options']['body'], true, 32, JSON_THROW_ON_ERROR);
		assert($rpc['params'][2] === ['gid', 'dir']);

		$hash = str_repeat('9', 40);
		$qbit = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => json_encode([['hash' => $hash, 'save_path' => '/downloads/task']], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		assert($this->qbittorrent($qbit, ['secret' => 'api-key'])->fetchSaveDir($hash) === '/downloads/task');
		assert(!str_contains($qbit->requests[0]['url'], 'includeFiles'));
	}

	public function testAria2RemovalPreservesHttp400RpcErrorInsteadOfHttpStatus(): void {
		$gid = '1234567890abcdef';
		$client = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => json_encode([
				'result' => ['gid' => $gid, 'status' => 'complete'],
			], JSON_THROW_ON_ERROR), 'headers' => []],
			['status' => 400, 'body' => json_encode([
				'jsonrpc' => '2.0',
				'id' => 'test',
				'error' => ['code' => 1, 'message' => 'Cannot remove download result'],
			], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		$downloader = $this->aria2($client);

		try {
			$downloader->remove($gid);
			throw new \Exception('Expected aria2 JSON-RPC removal error');
		} catch (RuntimeException $e) {
			assert(str_contains($e->getMessage(), 'Cannot remove download result'));
			assert(!str_contains($e->getMessage(), 'HTTP status 400'));
		}
	}

	public function testDownloaderRequestsAllowLocalEndpointsWithoutGlobalSwitch(): void {
		$client = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => 'v5.2.4', 'headers' => []],
			['status' => 200, 'body' => '2.15.1', 'headers' => []],
			['status' => 200, 'body' => json_encode(['result' => ['version' => '1.37.0']], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		$this->qbittorrent($client, ['secret' => 'api-key'])->testConnection();
		$this->aria2($client)->testConnection();

		assert(count($client->requests) === 3);
		foreach ($client->requests as $request) {
			assert(($request['options']['nextcloud']['allow_local_address'] ?? null) === true);
		}
	}

	public function testQbittorrentMagnetWithoutMetadataIsReportedInsteadOfFailing(): void {
		$fetching = str_repeat('5', 40);
		$stopped = str_repeat('6', 40);
		$items = [
			['hash' => $fetching, 'name' => $fetching, 'save_path' => '/downloads/task-source', 'state' => 'metaDL',
				'has_metadata' => false, 'eta' => '8640000'],
			['hash' => $stopped, 'name' => $stopped, 'save_path' => '/downloads/task-source', 'state' => 'stoppedDL',
				'has_metadata' => false, 'eta' => '8640000'],
		];
		$client = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => json_encode($items, JSON_THROW_ON_ERROR), 'headers' => []],
			['status' => 200, 'body' => json_encode([$items[0]], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		$downloader = $this->qbittorrent($client, ['secret' => 'api-key']);

		$tasks = $downloader->fetchTasks([$fetching, $stopped]);
		assert($tasks[$fetching]['status'] === 'metadata');
		assert($tasks[$fetching]['files'] === [] && $tasks[$fetching]['downloadComplete'] === false);
		assert($tasks[$stopped]['status'] === 'paused' && $tasks[$stopped]['downloadComplete'] === false);
		$single = $downloader->fetchTask($fetching);
		assert($single !== null && $single['status'] === 'metadata');
	}

	public function testQbittorrentTorrentWithMetadataStillRequiresFileDetails(): void {
		$hash = str_repeat('7', 40);
		$client = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => json_encode([[
				'hash' => $hash, 'name' => 'Complete torrent', 'save_path' => '/downloads/task-source',
				'state' => 'uploading', 'has_metadata' => true,
			]], JSON_THROW_ON_ERROR), 'headers' => []],
		]);

		try {
			$this->qbittorrent($client, ['secret' => 'api-key'])->fetchTask($hash);
			throw new \Exception('Expected missing file details to be rejected');
		} catch (RuntimeException $e) {
			assert(str_contains($e->getMessage(), 'did not include requested torrent file details'));
		}
	}

	public function testQbittorrentDefiniteRejectionsAreDistinguishedFromAmbiguousFailures(): void {
		$magnet = 'magnet:?xt=urn:btih:' . str_repeat('8', 40);
		foreach ([
			['status' => 409, 'body' => '', 'rejected' => true],
			['status' => 200, 'body' => 'Fails.', 'rejected' => true],
			['status' => 503, 'body' => '', 'rejected' => false],
		] as $case) {
			$client = new DownloaderClientTestHttpClient([
				['status' => 200, 'body' => '[]', 'headers' => []],
				['status' => $case['status'], 'body' => $case['body'], 'headers' => []],
			]);
			try {
				$this->qbittorrent($client, ['secret' => 'api-key'])->submit(['kind' => 'magnet', 'magnet' => $magnet], '/downloads/user-task', str_repeat('9', 32));
				throw new \Exception('Expected the add request to fail');
			} catch (RuntimeException $e) {
				assert(($e instanceof DownloaderRejectedException) === $case['rejected'], 'HTTP ' . $case['status']);
			}
		}

		// Failing before torrents/add is sent can never create a task.
		$unreachable = new DownloaderClientTestHttpClient([]);
		try {
			$this->qbittorrent($unreachable, ['secret' => 'api-key'])->submit(['kind' => 'magnet', 'magnet' => $magnet], '/downloads/user-task', str_repeat('9', 32));
			throw new \Exception('Expected the duplicate check to fail');
		} catch (DownloaderRejectedException $e) {
			assert(str_contains($e->getMessage(), 'could not be reached'));
		}
		assert(count($unreachable->requests) === 1);
	}

	public function testAria2SubmissionFailuresAreClassifiedByWhetherAnythingWasSent(): void {
		$authFailure = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => json_encode(['error' => ['code' => 1, 'message' => 'Unauthorized']], JSON_THROW_ON_ERROR), 'headers' => []],
		]);
		try {
			$this->aria2($authFailure)->submit(['kind' => 'url', 'url' => 'https://downloads.test/file.bin'], '/downloads/user-task', str_repeat('a', 32));
			throw new \Exception('Expected aria2 authentication failure');
		} catch (DownloaderRejectedException $e) {
			assert(str_contains($e->getMessage(), 'authentication failed'));
		}

		// No answer to the add call itself: aria2 may have created the task, so it stays ambiguous.
		$noAnswer = new DownloaderClientTestHttpClient([]);
		try {
			$this->aria2($noAnswer)->submit(['kind' => 'url', 'url' => 'https://downloads.test/file.bin'], '/downloads/user-task', str_repeat('a', 32));
			throw new \Exception('Expected aria2 transport failure');
		} catch (RuntimeException $e) {
			assert(!$e instanceof DownloaderRejectedException);
		}
	}

	public function testAria2DuplicateCheckIgnoresStoppedHistory(): void {
		$hash = str_repeat('e', 40);
		$reference = str_repeat('b', 32);
		$gid = substr($reference, 0, 16);
		$client = new DownloaderClientTestHttpClient([
			['status' => 200, 'body' => json_encode(['result' => []], JSON_THROW_ON_ERROR), 'headers' => []],
			['status' => 200, 'body' => json_encode(['result' => []], JSON_THROW_ON_ERROR), 'headers' => []],
			['status' => 200, 'body' => json_encode(['result' => $gid], JSON_THROW_ON_ERROR), 'headers' => []],
		]);

		$result = $this->aria2($client)->submit(['kind' => 'magnet', 'magnet' => 'magnet:?xt=urn:btih:' . $hash], '/downloads/user-task', $reference);

		assert($result['backendId'] === $gid);
		$methods = array_map(static fn (array $request): string => json_decode($request['options']['body'], true, 32, JSON_THROW_ON_ERROR)['method'], $client->requests);
		assert($methods === ['aria2.tellActive', 'aria2.tellWaiting', 'aria2.addUri']);
	}

	public function testTorrentInputRejectsControlCharactersAndEscapingPaths(): void {
		try {
			TorrentInput::parseMagnet("magnet:?xt=urn:btih:" . str_repeat('a', 40) . "\0");
			throw new \Exception('Expected control character rejection');
		} catch (InvalidArgumentException) {
			// Expected.
		}

		try {
			TorrentInput::validateRelativePath('../escape.bin');
			throw new \Exception('Expected traversal rejection');
		} catch (InvalidArgumentException) {
			// Expected.
		}

		assert(TorrentInput::validateRelativePath('folder\\file.bin') === 'folder/file.bin');
		assert(TorrentInput::MAX_TORRENT_BYTES === 5 * 1024 * 1024);
	}

	private function qbittorrent(DownloaderClientTestHttpClient $http, array $credentials, ?TestTempManager $tempManager = null): QbittorrentClient {
		return new QbittorrentClient($http, $this->config('qbittorrent', array_replace([
			'enabled' => true,
			'endpoint' => 'http://qbit.test:8080',
			'downloadDir' => '/downloads',
			'localDir' => '/downloads/qbittorrent',
		], $credentials)), $tempManager ?? new TestTempManager());
	}

	private function aria2(DownloaderClientTestHttpClient $http): Aria2Client {
		return new Aria2Client($http, $this->config('aria2', [
			'enabled' => true,
			'endpoint' => 'http://aria2.test:6800/jsonrpc',
			'secret' => 'aria-secret',
			'downloadDir' => '/downloads',
			'localDir' => '/downloads/aria2',
		]), new TestTempManager());
	}

	private function config(string $id, array $backend): DownloaderConfig {
		$store = new DownloaderClientTestConfigStore();
		$config = new DownloaderConfig($store, new DownloaderClientTestCrypto());
		$config->save([$id => $backend]);
		return $config;
	}
}

final class DownloaderClientTestConfigStore implements IConfig {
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

final class DownloaderClientTestCrypto implements ICrypto {
	public function encrypt(string $plainText, string $passphrase = ''): string {
		return 'enc:' . base64_encode($plainText);
	}

	public function decrypt(string $cipherText, string $passphrase = ''): string {
		if (!str_starts_with($cipherText, 'enc:')) {
			throw new RuntimeException('invalid ciphertext');
		}
		$value = base64_decode(substr($cipherText, 4), true);
		if (!is_string($value)) {
			throw new RuntimeException('invalid ciphertext');
		}
		return $value;
	}
}

final class DownloaderClientTestHttpClient implements IClientService {
	public array $requests = [];
	public array $multipartObservations = [];
	public array $bodyObservations = [];
	private array $responses;

	public function __construct(array $responses) {
		$this->responses = $responses;
	}

	public function newClient(): DownloaderClientTestHttpClientTransport {
		return new DownloaderClientTestHttpClientTransport($this);
	}

	public function send(string $method, string $url, array $options): DownloaderClientTestHttpResponse {
		$this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
		if (is_resource($options['body'] ?? null)) {
			$this->bodyObservations[] = ['path' => stream_get_meta_data($options['body'])['uri'], 'payload' => stream_get_contents($options['body'])];
		}
		foreach ($options['multipart'] ?? [] as $part) {
			if (!is_resource($part['contents'] ?? null)) {
				continue;
			}
			$stream = $part['contents'];
			$path = stream_get_meta_data($stream)['uri'];
			$payload = stream_get_contents($stream);
			$this->multipartObservations[] = ['path' => $path, 'payload' => $payload];
		}
		$response = array_shift($this->responses);
		if (!is_array($response)) {
			throw new RuntimeException('No fake HTTP response configured for ' . $method . ' ' . $url);
		}
		if (isset($response['throw'])) {
			throw $response['throw'];
		}
		$body = (string)$response['body'];
		if (is_resource($options['sink'] ?? null)) {
			if (isset($options['progress'])) {
				$options['progress'](strlen($body), strlen($body), 0, 0);
			}
			if (fwrite($options['sink'], $body) !== strlen($body) || !rewind($options['sink'])) {
				throw new RuntimeException('Unable to write fake HTTP response sink');
			}
		}
		return new DownloaderClientTestHttpResponse($response['status'], $response['body'], $response['headers'] ?? []);
	}
}

final class DownloaderClientTestHttpClientTransport {
	public function __construct(private DownloaderClientTestHttpClient $owner) {
	}

	public function get(string $url, array $options = []): DownloaderClientTestHttpResponse {
		return $this->owner->send('GET', $url, $options);
	}

	public function post(string $url, array $options = []): DownloaderClientTestHttpResponse {
		return $this->owner->send('POST', $url, $options);
	}
}

final class DownloaderClientTestHttpResponse {
	public function __construct(private int $status, private string $body, private array $headers) {
	}

	public function getStatusCode(): int {
		return $this->status;
	}

	public function getBody(): string {
		return $this->body;
	}

	public function getHeader(string $name): mixed {
		foreach ($this->headers as $header => $value) {
			if (strcasecmp($header, $name) === 0) {
				return $value;
			}
		}
		return '';
	}
}
