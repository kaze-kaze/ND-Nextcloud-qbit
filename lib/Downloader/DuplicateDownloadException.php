<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Downloader;

use RuntimeException;
use Throwable;

final class DuplicateDownloadException extends RuntimeException {
	private string $backendId;

	public function __construct(
		string $backendId,
		string $message = 'Torrent already exists on this downloader',
		?Throwable $previous = null
	) {
		$this->backendId = $backendId;
		parent::__construct($message, 0, $previous);
	}

	public function getBackendId(): string {
		return $this->backendId;
	}
}
