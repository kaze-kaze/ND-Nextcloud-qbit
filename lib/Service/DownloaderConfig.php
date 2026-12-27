<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Service;

use InvalidArgumentException;
use OCP\IConfig;
use OCP\Security\ICrypto;
use RuntimeException;

class DownloaderConfig {
    public const APP_ID = 'nddownloader_qbit';
    private const KEY = 'downloaders_v2';
    public const IDS = ['aria2', 'qbittorrent'];

    public function __construct(private IConfig $config, private ICrypto $crypto) {
    }

    private function read(): array {
        $raw = (string)$this->config->getAppValue(self::APP_ID, self::KEY, '');
        if ($raw === '') {
            return ['defaultDownloader' => 'aria2', 'downloaders' => []];
        }
        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException('Downloader settings are invalid');
        }
        return $data;
    }

    private function defaults(string $id): array {
        if (!in_array($id, self::IDS, true)) {
            throw new InvalidArgumentException('Unsupported downloader');
        }
        return [
            'id' => $id,
            'name' => $id === 'aria2' ? 'aria2' : 'qBittorrent',
            'enabled' => false,
            'endpoint' => '',
            'secret' => '',
            'username' => '',
            'password' => '',
            'downloadDir' => '/downloads',
            'localDir' => '/downloads/' . $id,
            'instanceId' => '',
            'capabilities' => ['url' => $id === 'aria2', 'magnet' => true, 'torrent' => true, 'torrentUrl' => true],
        ];
    }

    public function getBackend(string $id): array {
        $data = $this->read();
        $backend = array_replace($this->defaults($id), $data['downloaders'][$id] ?? []);
        foreach (['secret', 'password'] as $field) {
            if ($backend[$field] !== '') {
                try {
                    $backend[$field] = $this->crypto->decrypt($backend[$field]);
                } catch (\Throwable $e) {
                    throw new RuntimeException('Unable to decrypt downloader credentials; save new credentials in administration settings', 0, $e);
                }
            }
        }
        $backend['configured'] = $backend['endpoint'] !== '' && ($id === 'aria2'
            ? $backend['secret'] !== ''
            : ($backend['secret'] !== '' || ($backend['username'] !== '' && $backend['password'] !== '')));
        return $backend;
    }

    /** "auto" (default), "yes" (also with the Antivirus app) or "no"; set with occ, see the README. */
    public function getDirectLocalImportMode(): string {
        return (string)$this->config->getAppValue(self::APP_ID, 'direct_local_import', 'auto');
    }

    public function getDefaultDownloader(): string {
        return $this->read()['defaultDownloader'] ?? 'aria2';
    }

    public function getSettings(bool $admin): array {
        $data = $this->read();
        $backends = [];
        foreach (self::IDS as $id) {
            $backend = array_replace($this->defaults($id), $data['downloaders'][$id] ?? []);
            $item = [
                'id' => $id, 'name' => $backend['name'], 'enabled' => (bool)$backend['enabled'],
                'configured' => $backend['endpoint'] !== '' && ($id === 'aria2' ? $backend['secret'] !== ''
                    : ($backend['secret'] !== '' || ($backend['username'] !== '' && $backend['password'] !== ''))),
                'capabilities' => $backend['capabilities'],
            ];
            if ($admin) {
                foreach (['endpoint', 'downloadDir', 'localDir', 'username'] as $field) {
                    $item[$field] = $backend[$field];
                }
                $item['hasSecret'] = $backend['secret'] !== '';
                $item['hasPassword'] = $backend['password'] !== '';
            }
            $backends[] = $item;
        }
        return [
            'isAdmin' => $admin, 'defaultDownloader' => $data['defaultDownloader'] ?? 'aria2',
            'downloaders' => $backends,
            'domainAllowlist' => $admin ? $this->getPolicy('domainAllowlist', '') : '',
            'domainDenylist' => $admin ? $this->getPolicy('domainDenylist', '') : '',
            'allowPrivateNetwork' => $admin && (bool)$this->getPolicy('allowPrivateNetwork', false),
            'maxActiveTasksPerUser' => (int)$this->getPolicy('maxActiveTasksPerUser', 5),
        ];
    }

    public function getPolicy(string $key, mixed $default = null): mixed {
        $data = $this->read();
        if (array_key_exists($key, $data)) {
            return $data[$key];
        }
        $legacy = ['domainAllowlist' => 'domain_allowlist', 'domainDenylist' => 'domain_denylist',
            'allowPrivateNetwork' => 'allow_private_network', 'maxActiveTasksPerUser' => 'max_active_tasks_per_user'];
        if (!isset($legacy[$key])) {
            return $default;
        }
        $value = $this->config->getAppValue(self::APP_ID, $legacy[$key], $key === 'allowPrivateNetwork' ? 'no' : (string)$default);
        return $key === 'allowPrivateNetwork' ? $value === 'yes' : $value;
    }

    public function save(array $downloaders, ?string $defaultDownloader = null, array $policies = []): void {
        $data = $this->read();
        foreach ($downloaders as $id => $changes) {
            if (!is_array($changes)) {
                throw new InvalidArgumentException('Invalid downloader settings');
            }
            $backend = array_replace($this->defaults((string)$id), $data['downloaders'][$id] ?? []);
            $oldEndpoint = $backend['endpoint'];
            $oldDownloadDir = $backend['downloadDir'];
            foreach (['endpoint', 'downloadDir', 'localDir', 'username'] as $field) {
                if (array_key_exists($field, $changes)) {
                    if (!is_string($changes[$field])) {
                        throw new InvalidArgumentException('Invalid ' . $field);
                    }
                    $backend[$field] = trim($changes[$field]);
                }
            }
            $backend['endpoint'] = $this->validateEndpoint($backend['endpoint']);
            $backend['downloadDir'] = $this->validateDirectory($backend['downloadDir']);
            $backend['localDir'] = $this->validateDirectory($backend['localDir']);
            if (array_key_exists('enabled', $changes)) {
                $backend['enabled'] = filter_var($changes['enabled'], FILTER_VALIDATE_BOOL);
            }
            foreach (['secret' => 'clearSecret', 'password' => 'clearPassword'] as $field => $clear) {
                if (!empty($changes[$clear])) {
                    $backend[$field] = '';
                } elseif (isset($changes[$field]) && $changes[$field] !== '') {
                    if (!is_string($changes[$field]) || strlen($changes[$field]) > 4096) {
                        throw new InvalidArgumentException('Invalid credentials');
                    }
                    $backend[$field] = $this->crypto->encrypt($changes[$field]);
                }
            }
            if ($backend['enabled'] && ($backend['endpoint'] === '' || ($id === 'aria2' ? $backend['secret'] === ''
                : ($backend['secret'] === '' && ($backend['username'] === '' || $backend['password'] === ''))))) {
                throw new InvalidArgumentException('Enabled downloaders require an endpoint and credentials');
            }
            if ($backend['instanceId'] === '' || $oldEndpoint !== $backend['endpoint'] || $oldDownloadDir !== $backend['downloadDir']) {
                // Stable identity lets restoring an endpoint recover its tasks after a temporary config mistake.
                $backend['instanceId'] = hash('sha256', $id . "\0" . $backend['endpoint'] . "\0" . $backend['downloadDir']);
            }
            $data['downloaders'][$id] = $backend;
        }
        if ($defaultDownloader !== null) {
            if (!in_array($defaultDownloader, self::IDS, true)) {
                throw new InvalidArgumentException('Invalid default downloader');
            }
            $data['defaultDownloader'] = $defaultDownloader;
        }
        foreach (['domainAllowlist', 'domainDenylist'] as $field) {
            if (array_key_exists($field, $policies)) {
                if (!is_string($policies[$field]) || strlen($policies[$field]) > 8192) {
                    throw new InvalidArgumentException('Invalid domain policy');
                }
                $data[$field] = trim($policies[$field]);
            }
        }
        if (isset($policies['allowPrivateNetwork'])) {
            $data['allowPrivateNetwork'] = filter_var($policies['allowPrivateNetwork'], FILTER_VALIDATE_BOOL);
        }
        if (isset($policies['maxActiveTasksPerUser'])) {
            $limit = filter_var($policies['maxActiveTasksPerUser'], FILTER_VALIDATE_INT);
            if ($limit === false || $limit < 0 || $limit > 1000) {
                throw new InvalidArgumentException('Task limit must be between 0 and 1000');
            }
            $data['maxActiveTasksPerUser'] = $limit;
        }
        // Validate and encrypt every value before atomically replacing the config document.
        $this->config->setAppValue(self::APP_ID, self::KEY, json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function validateEndpoint(string $endpoint): string {
        if ($endpoint === '') {
            return '';
        }
        $parts = parse_url($endpoint);
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user'], $parts['pass']) || isset($parts['user'])
            || isset($parts['query']) || isset($parts['fragment']) || preg_match('/[\x00-\x20\x7f]/', $endpoint)) {
            throw new InvalidArgumentException('Endpoint must be an HTTP(S) URL without credentials, query or fragment');
        }
        return rtrim($endpoint, '/');
    }

    private function validateDirectory(string $path): string {
        $path = rtrim($path, '/');
        if ($path === '' || !str_starts_with($path, '/') || preg_match('/[\x00-\x1f\x7f\\\\]/', $path)
            || in_array('..', explode('/', $path), true) || in_array('.', explode('/', $path), true)) {
            throw new InvalidArgumentException('Download directories must be absolute, non-root paths without traversal');
        }
        return $path;
    }
}
