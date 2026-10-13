<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Downloader;

use RuntimeException;

/**
 * The downloader answered with a definite refusal, or the request failed before
 * anything was submitted. Unlike transport errors after a submission was sent,
 * no downloader task can exist as a result of the failed call.
 */
class DownloaderRejectedException extends RuntimeException {
}
