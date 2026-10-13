<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Downloader;

use InvalidArgumentException;
use OCA\NdDownloaderQbit\Service\DownloaderConfig;
use OCP\Http\Client\IClientService;
use OCP\ITempManager;
use RuntimeException;
use Throwable;

abstract class AbstractDownloaderClient implements DownloaderInterface {
	protected IClientService $clientService;
	protected DownloaderConfig $config;
	protected ITempManager $tempManager;

	public function __construct(IClientService $clientService, DownloaderConfig $config, ITempManager $tempManager) {
		$this->clientService = $clientService;
		$this->config = $config;
		$this->tempManager = $tempManager;
	}

	protected function endpoint(): string {
		$backend = $this->backendConfig();
		if (empty($backend['configured']) || !is_string($backend['endpoint'] ?? null) || trim($backend['endpoint']) === '') {
			throw new RuntimeException('Downloader endpoint is not configured');
		}
		$endpoint = trim($backend['endpoint']);
		$parts = parse_url($endpoint);
		if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
			throw new InvalidArgumentException('Downloader endpoint must be an HTTP(S) URL without embedded credentials, query, or fragment');
		}
		return rtrim($endpoint, '/');
	}

	protected function url(string $path): string {
		return $this->endpoint() . '/' . ltrim($path, '/');
	}

	protected function backendConfig(): array {
		$backend = $this->config->getBackend($this->getId());
		if (($backend['id'] ?? null) !== $this->getId()) {
			throw new RuntimeException('Downloader configuration returned an unexpected backend');
		}
		return $backend;
	}

	/**
	 * Redirects are disabled because credentials and torrent payloads must never be
	 * forwarded to a host other than the configured backend.
	 *
	 * The endpoint is chosen by an administrator and usually lives on loopback, a LAN
	 * or a container network, so local addresses are allowed for these requests only.
	 * This avoids enabling Nextcloud's global allow_local_remote_servers switch.
	 *
	 * @return array{status: int, body: string, headers: array}
	 */
	protected function http(string $method, string $url, array $options = []): array {
		$this->backendConfig();
		$options['timeout'] = $options['timeout'] ?? 30;
		$options['connect_timeout'] = $options['connect_timeout'] ?? 5;
		$options['allow_redirects'] = false;
		$options['max_redirects'] = 0;
		$options['http_errors'] = false;
		$options['nextcloud'] = array_replace($options['nextcloud'] ?? [], ['allow_local_address' => true]);
		$verb = strtolower($method);
		if (!in_array($verb, ['get', 'post'], true)) {
			throw new InvalidArgumentException('Unsupported HTTP method for downloader client');
		}
		try {
			$client = $this->clientService->newClient();
		} catch (Throwable $e) {
			throw new RuntimeException('Unable to communicate with the configured downloader', 0, $e);
		}
		if (!method_exists($client, $verb)) {
			throw new RuntimeException('Nextcloud HTTP client does not support ' . strtoupper($verb));
		}
		$tempPath = $this->tempManager->getTemporaryFile('.http-response');
		if ($tempPath === false) {
			throw new RuntimeException('Unable to allocate temporary downloader response storage');
		}
		$bodyStream = @fopen($tempPath, 'w+b');
		if ($bodyStream === false) {
			@unlink($tempPath);
			throw new RuntimeException('Unable to open temporary downloader response storage');
		}
		try {
			$options['sink'] = $bodyStream;
			$responseTooLarge = false;
			$options['progress'] = static function ($downloadTotal, $downloaded) use (&$responseTooLarge): void {
				if ($downloaded > 5242880 || $downloadTotal > 5242880) {
					$responseTooLarge = true;
					throw new RuntimeException('Downloader response exceeded the 5 MiB limit');
				}
			};
			try {
				$response = $client->{$verb}($url, $options);
				$status = (int)$response->getStatusCode();
				$headers = [];
				foreach (['Set-Cookie', 'Content-Type'] as $header) {
					if (method_exists($response, 'getHeader')) {
						$headers[strtolower($header)] = $response->getHeader($header);
					}
				}
			} catch (Throwable $e) {
				if ($responseTooLarge) {
					throw new RuntimeException('Downloader response exceeded the 5 MiB limit', 0, $e);
				}
				// The transport message names the internal endpoint; it stays on the previous exception only.
				throw new RuntimeException('Unable to communicate with the configured downloader', 0, $e);
			}
			rewind($bodyStream);
			$body = stream_get_contents($bodyStream, 5242881);
			if ($body === false || strlen($body) > 5242880) {
				throw new RuntimeException('Downloader response exceeded the 5 MiB limit');
			}
			if ($status >= 300 && $status < 400) {
				throw new RuntimeException('Downloader returned an HTTP redirect; redirects are disabled');
			}
			return ['status' => $status, 'body' => $body, 'headers' => $headers];
		} finally {
			if (is_resource($bodyStream)) {
				fclose($bodyStream);
			}
			@unlink($tempPath);
		}
	}

	protected function expectSuccess(array $response, string $operation): void {
		if ($response['status'] < 200 || $response['status'] >= 300) {
			throw new RuntimeException($operation . ' failed with HTTP status ' . $response['status']);
		}
	}

	protected function json(array $response, string $operation): array {
		$this->expectSuccess($response, $operation);
		try {
			$data = json_decode($response['body'], true, 64, JSON_THROW_ON_ERROR);
		} catch (Throwable $e) {
			throw new RuntimeException($operation . ' returned invalid JSON', 0, $e);
		}
		if (!is_array($data)) {
			throw new RuntimeException($operation . ' returned an unexpected JSON value');
		}
		return $data;
	}

	protected function id(string $backendId, string $pattern): string {
		if (!preg_match($pattern, $backendId)) {
			throw new InvalidArgumentException('Invalid backend task ID');
		}
		return $backendId;
	}

	protected function reference(string $reference): string {
		if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $reference)) {
			throw new InvalidArgumentException('Invalid submission reference');
		}
		return $reference;
	}

	protected function positiveInt(mixed $value): int {
		if (!is_numeric($value)) {
			return 0;
		}
		return max(0, (int)$value);
	}

	protected function number(mixed $value): float {
		return is_numeric($value) ? max(0.0, (float)$value) : 0.0;
	}

	protected function bool(mixed $value): bool {
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value) || is_float($value)) {
			return $value !== 0;
		}
		return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
	}

	protected function absolutePath(string $saveDir, string $relativePath): string {
		$relativePath = TorrentInput::validateRelativePath($relativePath);
		return rtrim($saveDir, '/') . '/' . $relativePath;
	}

	protected function asInteger(mixed $value): int {
		if (!is_numeric($value)) {
			return 0;
		}
		$float = (float)$value;
		if (!is_finite($float) || $float <= 0) {
			return 0;
		}
		return $float >= PHP_INT_MAX ? PHP_INT_MAX : (int)$float;
	}
}
