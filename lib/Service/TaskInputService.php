<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Service;

use InvalidArgumentException;
use OCP\Http\Client\IClientService;
use OCP\ITempManager;
use OCP\Security\IRemoteHostValidator;
use RuntimeException;

class TaskInputService {
    public const MAX_TORRENT_BYTES = 5242880;

    public function __construct(
        private UrlValidator $validator,
        private IClientService $clients,
        private ITempManager $tempManager,
        private IRemoteHostValidator $remoteHostValidator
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
        $this->validateTorrentUrl($url);
        $path = $this->tempManager->getTemporaryFile('.torrent');
        if ($path === false) {
            throw new RuntimeException('Unable to allocate temporary torrent storage');
        }
        try {
            $deadline = microtime(true) + 20;
            // This client never receives downloader credentials or forwards signed URLs as Referer.
            $response = $this->clients->newClient()->get($url, [
                'timeout' => 20, 'connect_timeout' => 5, 'http_errors' => false, 'cookies' => false,
                'allow_redirects' => [
                    'max' => 5, 'protocols' => ['http', 'https'], 'referer' => false,
                    'on_redirect' => function ($request, $response, $uri) use ($deadline): void {
                        $target = (string)$uri;
                        $this->validateTorrentUrl($target);
                        if (strtolower($request->getUri()->getScheme()) === 'https'
                            && strtolower($uri->getScheme()) !== 'https') {
                            throw new InvalidArgumentException('Torrent URL redirects must not downgrade HTTPS to HTTP');
                        }
                        $this->validator->validate($target);
                        // A custom callback replaces Nextcloud's redirect guard; retain its host check.
                        if (!$this->remoteHostValidator->isValid((string)parse_url($target, PHP_URL_HOST))) {
                            throw new InvalidArgumentException('Torrent URL redirect points to a restricted host');
                        }
                        if (microtime(true) > $deadline) {
                            throw new InvalidArgumentException('Torrent metadata retrieval timed out');
                        }
                    },
                ],
                'headers' => ['Accept' => 'application/x-bittorrent', 'Accept-Encoding' => 'identity'],
                // A path is reopened for each response, discarding any redirect response body.
                'decode_content' => false, 'sink' => $path,
                'progress' => static function ($total, $downloaded) use ($deadline): void {
                    if ($downloaded > self::MAX_TORRENT_BYTES || $total > self::MAX_TORRENT_BYTES) {
                        throw new InvalidArgumentException('Torrent file exceeds the 5 MiB limit');
                    }
                    if (microtime(true) > $deadline) {
                        throw new InvalidArgumentException('Torrent metadata retrieval timed out');
                    }
                },
            ]);
            if ($response->getStatusCode() !== 200) {
                throw new InvalidArgumentException('Torrent URL returned HTTP ' . $response->getStatusCode() . '; check that the download link is valid');
            }
            $bytes = @file_get_contents($path, false, null, 0, self::MAX_TORRENT_BYTES + 1);
            if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_TORRENT_BYTES) {
                throw new InvalidArgumentException('Invalid or oversized torrent file');
            }
            if ($bytes[0] !== 'd') {
                throw new InvalidArgumentException('Torrent URL did not return a torrent file; the link may have expired or require authentication');
            }
            return base64_encode($bytes);
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new InvalidArgumentException('Unable to retrieve torrent metadata; upload the .torrent file instead', 0, $e);
        } finally {
            @unlink($path);
        }
    }

    private function validateTorrentUrl(string $url): void {
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || strlen($url) > 65536 || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new InvalidArgumentException('qBittorrent URL downloads require an HTTP(S) torrent URL without embedded credentials');
        }
    }
}
