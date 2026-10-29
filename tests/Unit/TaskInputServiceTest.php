<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Tests\Unit;

use InvalidArgumentException;
use OCA\NdDownloaderQbit\Downloader\TorrentInput;
use OCA\NdDownloaderQbit\Service\TaskInputService;
use OCA\NdDownloaderQbit\Service\UrlValidator;
use OCA\NdDownloaderQbit\Tests\Support\InMemoryConfig;
use OCA\NdDownloaderQbit\Tests\Support\TestTempManager;
use OCA\NdDownloaderQbit\Tests\Support\TestRemoteHostValidator;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use RuntimeException;

class TaskInputServiceTest {
	public function testSignedTorrentUrlFollowsRedirectWithoutAFileExtension(): void {
		$source = 'https://198.51.100.1/api/rss/download?sign=fixture%2Bsignature&tid=42';
		$target = 'https://203.0.113.2/?token=fixture%2Ftoken&expires=123';
		$body = 'd4:infod6:lengthi10e4:name4:test12:piece lengthi16384e6:pieces20:' . str_repeat("\0", 20) . 'ee';
		$tempManager = new TestTempManager();
		$client = new TaskInputServiceTestClient($body, false, [$target]);

		$result = $this->service($client, $tempManager)->prepare(['kind' => 'url', 'url' => $source], 'qbittorrent');

		assert($result['kind'] === 'torrent');
		assert(base64_decode($result['torrent'], true) === $body, 'Redirect response bodies must not contaminate the torrent');
		assert(TorrentInput::parseTorrentBase64($result['torrent'])['name'] === 'test');
		assert($client->requestedUrls === [$source, $target], 'Signed query parameters must be preserved');
		assert($client->requestOptions['allow_redirects']['max'] === 5);
		assert($client->requestOptions['allow_redirects']['referer'] === false);
		assert(!isset($client->requestOptions['headers']['Authorization']));
		assert(!isset($client->requestOptions['headers']['Cookie']));
		assert(!file_exists($tempManager->paths[0]));
		$tempManager->cleanup();
	}

	public function testTorrentRedirectsRecheckAddressAndDomainPoliciesBeforeRequestingTheTarget(): void {
		$source = 'https://198.51.100.1/download?sign=fixture';
		$cases = [
			['https://127.0.0.1/private', []],
			['https://169.254.169.254/metadata', []],
			['https://[::ffff:7f00:1]/private', []],
			['https://203.0.113.2/download', ['domain_allowlist' => '198.51.100.1']],
			['https://203.0.113.2/download', ['domain_denylist' => '203.0.113.2']],
		];
		foreach ($cases as [$target, $policies]) {
			$config = new InMemoryConfig();
			foreach ($policies as $key => $value) {
				$config->setAppValue('nddownloader_qbit', $key, $value);
			}
			$tempManager = new TestTempManager();
			$client = new TaskInputServiceTestClient('must not be downloaded', false, [$target]);
			try {
				$this->service($client, $tempManager, new UrlValidator($config))->prepare(['kind' => 'url', 'url' => $source], 'qbittorrent');
				throw new \Exception('Expected the redirect target to be rejected');
			} catch (InvalidArgumentException) {
				assert($client->requestedUrls === [$source], 'Blocked redirect targets must not receive a request');
			}
			assert(!file_exists($tempManager->paths[0]));
			$tempManager->cleanup();
		}
	}

	public function testTorrentRedirectRetainsNextcloudHostProtectionWhenPrivateDownloadsAreAllowed(): void {
		$config = new InMemoryConfig();
		$config->setAppValue('nddownloader_qbit', 'allow_private_network', 'yes');
		$tempManager = new TestTempManager();
		$client = new TaskInputServiceTestClient('private response', false, ['https://192.168.1.5/private']);
		$remoteHosts = new TestRemoteHostValidator(['192.168.1.5']);
		$source = 'https://198.51.100.1/download';

		try {
			$this->service($client, $tempManager, new UrlValidator($config), $remoteHosts)->prepare(['kind' => 'url', 'url' => $source], 'qbittorrent');
			throw new \Exception('Expected Nextcloud host protection to reject the redirect');
		} catch (InvalidArgumentException $error) {
			assert(str_contains($error->getMessage(), 'restricted host'));
			assert($remoteHosts->hosts === ['192.168.1.5']);
			assert($client->requestedUrls === [$source]);
		}
		assert(!file_exists($tempManager->paths[0]));
		$tempManager->cleanup();
	}

	public function testTorrentRedirectRejectsUnsafeSchemesCredentialsAndHttpsDowngrades(): void {
		$source = 'https://198.51.100.1/download';
		foreach (['ftp://203.0.113.2/file', 'http://203.0.113.2/file', 'https://user:password@203.0.113.2/file'] as $target) {
			$tempManager = new TestTempManager();
			$client = new TaskInputServiceTestClient('must not be downloaded', false, [$target]);
			try {
				$this->service($client, $tempManager)->prepare(['kind' => 'url', 'url' => $source], 'qbittorrent');
				throw new \Exception('Expected the unsafe redirect to fail');
			} catch (InvalidArgumentException) {
				assert($client->requestedUrls === [$source]);
			}
			assert(!file_exists($tempManager->paths[0]));
			$tempManager->cleanup();
		}
	}

	public function testTorrentRedirectLoopAndOversizeFinalResponseCleanTemporaryStorage(): void {
		$target = 'https://203.0.113.2/download';
		foreach ([
			new TaskInputServiceTestClient('unreachable', false, array_fill(0, 6, $target)),
			new TaskInputServiceTestClient(str_repeat('x', TaskInputService::MAX_TORRENT_BYTES + 1), false, [$target]),
		] as $client) {
			$tempManager = new TestTempManager();
			try {
				$this->service($client, $tempManager)->prepare(['kind' => 'url', 'url' => 'https://198.51.100.1/download'], 'qbittorrent');
				throw new \Exception('Expected bounded torrent retrieval to fail');
			} catch (InvalidArgumentException) {
				assert(count($client->requestedUrls) <= 6);
			}
			assert(!file_exists($tempManager->paths[0]));
			$tempManager->cleanup();
		}
	}

	public function testExpiredTorrentUrlReportsHttpStatusWithoutExposingItsSignature(): void {
		$tempManager = new TestTempManager();
		$client = new TaskInputServiceTestClient('expired download link', false, [], 403);
		try {
			$this->service($client, $tempManager)->prepare(['kind' => 'url', 'url' => 'https://198.51.100.1/download?sign=fixture-secret'], 'qbittorrent');
			throw new \Exception('Expected an expired URL to fail');
		} catch (InvalidArgumentException $error) {
			assert(str_contains($error->getMessage(), 'HTTP 403'));
			assert(!str_contains($error->getMessage(), 'fixture-secret'));
			assert($client->requestOptions['http_errors'] === false);
		}
		assert(!file_exists($tempManager->paths[0]));
		$tempManager->cleanup();
	}

	public function testRemoteTorrentUsesManagedTemporaryStorageAndKeepsFiveMibLimit(): void {
		$body = 'd' . str_repeat('t', TaskInputService::MAX_TORRENT_BYTES - 1);
		$tempManager = new TestTempManager();
		$client = new TaskInputServiceTestClient($body);
		$service = $this->service($client, $tempManager);

		$result = $service->prepare(['kind' => 'url', 'url' => 'https://198.51.100.1/example.torrent'], 'qbittorrent');

		assert($result['kind'] === 'torrent');
		assert(base64_decode($result['torrent'], true) === $body);
		assert(count($client->sinkObservations) === 1);
		$path = $tempManager->paths[0];
		assert($client->sinkObservations[0]['path'] === $path);
		assert($client->sinkObservations[0]['existsDuring'] === true);
		assert(!file_exists($path), 'Managed response temporary file must be removed after success');
		$tempManager->cleanup();
	}

	public function testTorrentUrlRejectsJsonAndHtmlErrorResponsesWithoutExposingTheirContents(): void {
		foreach (['{"code":1,"message":"fixture-secret"}', '<html>Login required: fixture-secret</html>'] as $body) {
			$tempManager = new TestTempManager();
			$client = new TaskInputServiceTestClient($body);
			try {
				$this->service($client, $tempManager)->prepare(['kind' => 'url', 'url' => 'https://198.51.100.1/download?sign=fixture-secret'], 'qbittorrent');
				throw new \Exception('Expected a non-torrent response to be rejected');
			} catch (InvalidArgumentException $error) {
				assert(str_contains($error->getMessage(), 'did not return a torrent file'));
				assert(!str_contains($error->getMessage(), 'fixture-secret'));
			}
			assert(!file_exists($tempManager->paths[0]));
			$tempManager->cleanup();
		}
	}

	public function testRemoteTorrentCleansManagedStorageAfterOversizeAndTransportFailure(): void {
		$tempManager = new TestTempManager();
		$client = new TaskInputServiceTestClient(str_repeat('x', TaskInputService::MAX_TORRENT_BYTES + 1));
		try {
			$this->service($client, $tempManager)->prepare(
				['kind' => 'url', 'url' => 'https://198.51.100.1/oversize.torrent'], 'qbittorrent'
			);
			throw new \Exception('Expected the 5 MiB torrent limit to be enforced');
		} catch (InvalidArgumentException $error) {
			assert(str_contains($error->getMessage(), '5 MiB'));
		}
		assert(!file_exists($tempManager->paths[0]));
		$tempManager->cleanup();

		$tempManager = new TestTempManager();
		$client = new TaskInputServiceTestClient('partial', true);
		try {
			$this->service($client, $tempManager)->prepare(
				['kind' => 'url', 'url' => 'https://198.51.100.1/failure.torrent'], 'qbittorrent'
			);
			throw new \Exception('Expected the torrent request to fail');
		} catch (InvalidArgumentException $error) {
			assert($error->getPrevious() instanceof RuntimeException);
		}
		assert(!file_exists($tempManager->paths[0]));
		$tempManager->cleanup();
	}

	private function service(
		TaskInputServiceTestClient $client, TestTempManager $tempManager,
		?UrlValidator $validator = null, ?TestRemoteHostValidator $remoteHosts = null
	): TaskInputService {
		$config = new class implements IConfig {
			public function getAppValue(string $app, string $key, $default = null) { return $default; }
			public function setAppValue(string $app, string $key, $value) {}
			public function deleteAppValue(string $app, string $key) {}
			public function getSystemValue(string $key, $default = null) { return $default; }
		};
		$validator ??= new class($config) extends UrlValidator {
			public function validate(string $url): void {}
		};
		return new TaskInputService($validator, $client, $tempManager, $remoteHosts ?? new TestRemoteHostValidator());
	}
}

final class TaskInputServiceTestClient implements IClientService {
	public array $sinkObservations = [];
	public array $requestedUrls = [];
	public array $requestOptions = [];

	public function __construct(private string $body, private bool $fail = false, private array $redirects = [], private int $status = 200) {
	}

	public function newClient(): TaskInputServiceTestTransport {
		return new TaskInputServiceTestTransport($this);
	}

	public function get(string $url, array $options): TaskInputServiceTestResponse {
		$this->requestedUrls[] = $url;
		$this->requestOptions = $options;
		if ($this->fail) {
			throw new RuntimeException('Simulated torrent fetch failure');
		}
		foreach ($this->redirects as $index => $target) {
			$this->writeResponse($options, str_repeat('redirect response body ', 20));
			$redirectOptions = $options['allow_redirects'] ?? false;
			if ($redirectOptions === false) {
				return new TaskInputServiceTestResponse(302);
			}
			if ($index >= $redirectOptions['max']) {
				throw new RuntimeException('Too many redirects');
			}
			$redirectOptions['on_redirect'](new TaskInputServiceTestRequest($url), new TaskInputServiceTestResponse(302), new TaskInputServiceTestUri($target));
			$this->requestedUrls[] = $target;
			$url = $target;
		}
		$this->writeResponse($options, $this->body);
		return new TaskInputServiceTestResponse($this->status);
	}

	private function writeResponse(array $options, string $body): void {
		$sink = $options['sink'];
		$path = is_resource($sink) ? stream_get_meta_data($sink)['uri'] : $sink;
		$this->sinkObservations[] = ['path' => $path, 'existsDuring' => is_file($path)];
		if (isset($options['progress'])) {
			$options['progress'](strlen($body), strlen($body));
		}
		$written = is_resource($sink) ? fwrite($sink, $body) : file_put_contents($sink, $body);
		if ($written !== strlen($body)) {
			throw new RuntimeException('Unable to write fake response');
		}
	}
}

final class TaskInputServiceTestRequest {
	public function __construct(private string $url) {
	}

	public function getUri(): TaskInputServiceTestUri {
		return new TaskInputServiceTestUri($this->url);
	}
}

final class TaskInputServiceTestUri {
	public function __construct(private string $url) {
	}

	public function __toString(): string {
		return $this->url;
	}

	public function getScheme(): string {
		return (string)parse_url($this->url, PHP_URL_SCHEME);
	}
}

final class TaskInputServiceTestTransport {
	public function __construct(private TaskInputServiceTestClient $client) {
	}

	public function get(string $url, array $options): TaskInputServiceTestResponse {
		return $this->client->get($url, $options);
	}
}

final class TaskInputServiceTestResponse {
	public function __construct(private int $status) {
	}

	public function getStatusCode(): int {
		return $this->status;
	}
}
