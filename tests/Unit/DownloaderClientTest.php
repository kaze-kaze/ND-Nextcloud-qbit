<?php

declare(strict_types=1);

namespace OCA\NdDownloader\Tests\Unit;

use InvalidArgumentException;
use OCA\NdDownloader\Downloader\Aria2Client;
use OCA\NdDownloader\Downloader\DuplicateDownloadException;
use OCA\NdDownloader\Downloader\QbittorrentClient;
use OCA\NdDownloader\Downloader\TorrentInput;
use OCA\NdDownloader\Service\DownloaderConfig;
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
		assert($tasks[$hash]['files'][0]['selected'] === true);
		assert($tasks[$hash]['files'][1]['selected'] === false);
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

	public function testAria2HttpSubmissionDisablesRedirectsWithoutTorrentLookup(): void {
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
		assert(($rpc['params'][2]['max-http-redirections'] ?? null) === '0');
		assert(!str_contains($client->requests[0]['url'], '/mdxp'));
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

	private function qbittorrent(DownloaderClientTestHttpClient $http, array $credentials): QbittorrentClient {
		return new QbittorrentClient($http, $this->config('qbittorrent', array_replace([
			'enabled' => true,
			'endpoint' => 'http://qbit.test:8080',
			'downloadDir' => '/downloads',
			'localDir' => '/downloads/qbittorrent',
		], $credentials)));
	}

	private function aria2(DownloaderClientTestHttpClient $http): Aria2Client {
		return new Aria2Client($http, $this->config('aria2', [
			'enabled' => true,
			'endpoint' => 'http://aria2.test:6800/jsonrpc',
			'secret' => 'aria-secret',
			'downloadDir' => '/downloads',
			'localDir' => '/downloads/aria2',
		]));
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
	private array $responses;

	public function __construct(array $responses) {
		$this->responses = $responses;
	}

	public function newClient(): DownloaderClientTestHttpClientTransport {
		return new DownloaderClientTestHttpClientTransport($this);
	}

	public function send(string $method, string $url, array $options): DownloaderClientTestHttpResponse {
		$this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
		$response = array_shift($this->responses);
		if (!is_array($response)) {
			throw new RuntimeException('No fake HTTP response configured for ' . $method . ' ' . $url);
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
