<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Tests\Unit;

use InvalidArgumentException;
use OCA\NdDownloaderQbit\Service\TaskInputService;
use OCA\NdDownloaderQbit\Service\UrlValidator;
use OCA\NdDownloaderQbit\Tests\Support\TestTempManager;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use RuntimeException;

class TaskInputServiceTest {
	public function testRemoteTorrentUsesManagedTemporaryStorageAndKeepsFiveMibLimit(): void {
		$body = str_repeat('t', TaskInputService::MAX_TORRENT_BYTES);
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

	private function service(TaskInputServiceTestClient $client, TestTempManager $tempManager): TaskInputService {
		$config = new class implements IConfig {
			public function getAppValue(string $app, string $key, $default = null) { return $default; }
			public function setAppValue(string $app, string $key, $value) {}
			public function deleteAppValue(string $app, string $key) {}
			public function getSystemValue(string $key, $default = null) { return $default; }
		};
		$validator = new class($config) extends UrlValidator {
			public function validate(string $url): void {}
		};
		return new TaskInputService($validator, $client, $tempManager);
	}
}

final class TaskInputServiceTestClient implements IClientService {
	public array $sinkObservations = [];

	public function __construct(private string $body, private bool $fail = false) {
	}

	public function newClient(): TaskInputServiceTestTransport {
		return new TaskInputServiceTestTransport($this);
	}

	public function get(string $url, array $options): TaskInputServiceTestResponse {
		$sink = $options['sink'];
		$path = stream_get_meta_data($sink)['uri'];
		$this->sinkObservations[] = ['path' => $path, 'existsDuring' => is_file($path)];
		if ($this->fail) {
			throw new RuntimeException('Simulated torrent fetch failure');
		}
		if (isset($options['progress'])) {
			$options['progress'](strlen($this->body), strlen($this->body));
		}
		if (fwrite($sink, $this->body) !== strlen($this->body)) {
			throw new RuntimeException('Unable to write fake response');
		}
		return new TaskInputServiceTestResponse(200);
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
