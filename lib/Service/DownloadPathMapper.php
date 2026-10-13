<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Service;

use InvalidArgumentException;
use RuntimeException;

/** Maps backend-visible download paths to their local mount paths safely. */
class DownloadPathMapper {
    public function normalizeAbsolutePath(string $path): string {
        if ($path === '' || str_contains($path, "\0") || !str_starts_with($path, '/')) {
            throw new InvalidArgumentException('Download path must be an absolute path');
        }

        $segments = explode('/', $path);
        $clean = [];
        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }
            if ($segment === '.' || $segment === '..' || preg_match('/[\x00-\x1f\x7f]/', $segment)) {
                throw new InvalidArgumentException('Invalid path segment');
            }
            $clean[] = $segment;
        }

        return '/' . implode('/', $clean);
    }

    public function normalizeRelativePath(string $path): string {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, "\0") || str_contains($path, '\\')) {
            throw new InvalidArgumentException('Invalid relative download path');
        }

        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..'
                || preg_match('/[\x00-\x1f\x7f\x5c]/', $segment)) {
                throw new InvalidArgumentException('Invalid relative download path');
            }
        }

        return implode('/', $segments);
    }

    public function backendToLocalPath(string $path, string $backendRoot, string $localRoot): string {
        $path = $this->normalizeAbsolutePath($path);
        $backendRoot = $this->normalizeAbsolutePath($backendRoot);
        $localRoot = $this->normalizeAbsolutePath($localRoot);

        if ($path !== $backendRoot && !str_starts_with($path, rtrim($backendRoot, '/') . '/')) {
            throw new RuntimeException('Backend path is outside its configured download directory');
        }

        $relativePath = ltrim(substr($path, strlen($backendRoot)), '/');
        return $relativePath === '' ? $localRoot : rtrim($localRoot, '/') . '/' . $relativePath;
    }

    public function isWithin(string $path, string $root): bool {
        $path = $this->normalizeAbsolutePath($path);
        $root = $this->normalizeAbsolutePath($root);
        return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
    }

    /** Checks each path component with lstat so links in ancestors are rejected too. */
    public function assertNoSymlinkComponents(string $path, bool $mustExist = true): ?array {
        $path = $this->normalizeAbsolutePath($path);
        $segments = array_values(array_filter(explode('/', $path), static fn (string $part): bool => $part !== ''));
        $current = '';
        $lastStat = null;

        foreach ($segments as $segment) {
            $current .= '/' . $segment;
            clearstatcache(true, $current);
            $stat = @lstat($current);
            if ($stat === false) {
                if (!$mustExist) {
                    // lstat also fails on denied access: confirm absence in an accessible parent.
                    $parent = dirname($current);
                    $entries = is_executable($parent) ? @scandir($parent, SCANDIR_SORT_NONE) : false;
                    if (is_array($entries) && !in_array($segment, $entries, true)) {
                        return null;
                    }
                    throw new RuntimeException('Unable to inspect download path');
                }
                throw new RuntimeException('Download path does not exist');
            }

            if (($stat['mode'] & 0170000) === 0120000) {
                throw new RuntimeException('Symbolic links are not allowed in download paths');
            }
            $lastStat = $stat;
        }

        if ($path === '/') {
            $lastStat = @lstat('/');
        }
        return $lastStat === false ? null : $lastStat;
    }

    public function assertDirectory(string $path): array {
        $stat = $this->assertNoSymlinkComponents($path);
        if ($stat === null || ($stat['mode'] & 0170000) !== 0040000) {
            throw new RuntimeException('Download path is not a directory');
        }
        return $stat;
    }

    public function assertRegularFile(string $path): array {
        $stat = $this->assertNoSymlinkComponents($path);
        if ($stat === null || ($stat['mode'] & 0170000) !== 0100000) {
            throw new RuntimeException('Download path is not a regular file');
        }
        return $stat;
    }
}
