<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Service;

use InvalidArgumentException;
use OCP\Http\Client\IClientService;
use OCP\ITempManager;
use RuntimeException;

class TaskInputService {
    public const MAX_TORRENT_BYTES = 5242880;

    public function __construct(
        private UrlValidator $validator,
        private IClientService $clients,
        private ITempManager $tempManager
    ) {
    }

    public function prepare(array $input, string $downloader): array {
        $kind = $input['kind'] ?? 'url';
        if (!in_array($kind, ['url', 'magnet', 'torrent'], true)) {
            throw new InvalidArgumentException('Unsupported download type');
        }
        $filename = trim((string)($input['filename'] ?? ''));
        // Invalid UTF-8 would later break JSON encoding of the user's whole task list.
        if (strlen($filename) > 255 || preg_match('/[\x00-\x1f\x7f\/\\\\]/', $filename)
            || preg_match('//u', $filename) !== 1 || in_array($filename, ['.', '..'], true)) {
            throw new InvalidArgumentException('Invalid file name');
        }
        $source = trim((string)($input[$kind] ?? ''));
        if ($source === '') {
            throw new InvalidArgumentException('Download source is required');
        }
        if ($kind === 'torrent') {
            if (strlen($source) > (int)ceil(self::MAX_TORRENT_BYTES / 3) * 4) {
                throw new InvalidArgumentException('Torrent file exceeds the 5 MiB limit');
            }
            $bytes = base64_decode($source, true);
            if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_TORRENT_BYTES) {
                throw new InvalidArgumentException('Invalid Base64 torrent data');
            }
        } else {
            if (strlen($source) > 65536 || preg_match('/[\x00-\x1f\x7f]/', $source)) {
                throw new InvalidArgumentException('Invalid download source');
            }
            $this->validator->validate($source);
            if ($kind === 'magnet' && !str_starts_with(strtolower($source), 'magnet:?')) {
                throw new InvalidArgumentException('A Magnet URI is required');
            }
            if ($kind === 'url' && str_starts_with(strtolower($source), 'magnet:')) {
                throw new InvalidArgumentException('Choose the Magnet download type');
            }
        }
        if ($downloader === 'qbittorrent' && $kind === 'url') {
            $source = $this->fetchTorrent($source);
            $kind = 'torrent';
        }
        return ['kind' => $kind, $kind => $source, 'filename' => $filename];
    }

    private function fetchTorrent(string $url): string {
        if (!in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            throw new InvalidArgumentException('qBittorrent URL downloads require an HTTP(S) torrent file');
        }
        $path = $this->tempManager->getTemporaryFile('.torrent');
        if ($path === false) {
            throw new RuntimeException('Unable to allocate temporary torrent storage');
        }
        $stream = @fopen($path, 'w+b');
        if ($stream === false) {
            @unlink($path);
            throw new RuntimeException('Unable to open temporary torrent storage');
        }
        try {
            // This client never receives downloader credentials. Redirects are deliberately rejected.
            $response = $this->clients->newClient()->get($url, [
                'timeout' => 20, 'connect_timeout' => 5, 'allow_redirects' => false,
                'headers' => ['Accept' => 'application/x-bittorrent', 'Accept-Encoding' => 'identity'],
                'decode_content' => false, 'sink' => $stream,
                'progress' => static function ($total, $downloaded): void {
                    if ($downloaded > self::MAX_TORRENT_BYTES || $total > self::MAX_TORRENT_BYTES) {
                        throw new InvalidArgumentException('Torrent file exceeds the 5 MiB limit');
                    }
                },
            ]);
            if ($response->getStatusCode() !== 200) {
                throw new InvalidArgumentException('Torrent URL must return a file directly (HTTP 200), without redirects');
            }
            rewind($stream);
            $bytes = stream_get_contents($stream, self::MAX_TORRENT_BYTES + 1);
            if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_TORRENT_BYTES) {
                throw new InvalidArgumentException('Invalid or oversized torrent file');
            }
            return base64_encode($bytes);
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new InvalidArgumentException('Unable to retrieve torrent metadata; upload the .torrent file instead', 0, $e);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            @unlink($path);
        }
    }
}
