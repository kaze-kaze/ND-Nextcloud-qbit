<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Tests\Unit;

use OCA\NdDownloaderQbit\Service\DownloaderConfig;
use OCP\IConfig;
use OCP\Security\ICrypto;
use RuntimeException;

class DownloaderConfigTest {
    private function createConfig(?DownloaderConfigTestMemoryConfig $store = null, ?DownloaderConfigTestCrypto $crypto = null): array {
        $store ??= new DownloaderConfigTestMemoryConfig();
        $crypto ??= new DownloaderConfigTestCrypto();

        return [new DownloaderConfig($store, $crypto), $store, $crypto];
    }

    private function enabledBackends(): array {
        return [
            'aria2' => [
                'enabled' => true,
                'endpoint' => 'https://aria.example/rpc',
                'secret' => 'aria-secret-cleartext',
            ],
            'qbittorrent' => [
                'enabled' => true,
                'endpoint' => 'https://qbit.example',
                'username' => 'qbit-user',
                'password' => 'qbit-password-cleartext',
            ],
        ];
    }

    public function testCredentialsAreEncryptedAtRestAndHiddenFromSettings(): void {
        [$config, $store] = $this->createConfig();
        $config->save($this->enabledBackends(), 'aria2');

        $raw = (string)$store->getAppValue(DownloaderConfig::APP_ID, 'downloaders_v2', '');
        assert($raw !== '');
        assert(!str_contains($raw, 'aria-secret-cleartext'));
        assert(!str_contains($raw, 'qbit-password-cleartext'));

        $aria2 = $config->getBackend('aria2');
        $qbittorrent = $config->getBackend('qbittorrent');
        assert($aria2['secret'] === 'aria-secret-cleartext');
        assert($qbittorrent['password'] === 'qbit-password-cleartext');

        $publicSettings = json_encode($config->getSettings(false), JSON_THROW_ON_ERROR);
        $adminSettings = json_encode($config->getSettings(true), JSON_THROW_ON_ERROR);
        foreach (['aria-secret-cleartext', 'qbit-password-cleartext'] as $credential) {
            assert(!str_contains($publicSettings, $credential));
            assert(!str_contains($adminSettings, $credential));
        }
        assert(str_contains($adminSettings, 'hasSecret'));
        assert(str_contains($adminSettings, 'hasPassword'));
    }

    public function testEmptyCredentialsPreserveValuesAndExplicitClearRemovesThem(): void {
        [$config] = $this->createConfig();
        $config->save($this->enabledBackends(), 'aria2');

        $config->save([
            'aria2' => ['secret' => ''],
            'qbittorrent' => ['password' => ''],
        ]);

        assert($config->getBackend('aria2')['secret'] === 'aria-secret-cleartext');
        assert($config->getBackend('qbittorrent')['password'] === 'qbit-password-cleartext');

        $config->save([
            'aria2' => ['enabled' => false, 'clearSecret' => true],
            'qbittorrent' => ['enabled' => false, 'clearPassword' => true],
        ]);

        assert($config->getBackend('aria2')['secret'] === '');
        assert($config->getBackend('qbittorrent')['password'] === '');
    }

    public function testEncryptionFailureDoesNotReplaceStoredSettings(): void {
        $store = new DownloaderConfigTestMemoryConfig();
        $crypto = new DownloaderConfigTestCrypto();
        [$config] = $this->createConfig($store, $crypto);
        $config->save($this->enabledBackends(), 'aria2');
        $savedBeforeFailure = $store->getAppValue(DownloaderConfig::APP_ID, 'downloaders_v2', '');

        $crypto->failEncrypt = true;
        try {
            $config->save(['aria2' => ['secret' => 'replacement-secret-cleartext']]);
            throw new \Exception('Expected credential encryption to fail');
        } catch (RuntimeException $e) {
            assert(!str_contains($e->getMessage(), 'replacement-secret-cleartext'));
        }

        assert($store->getAppValue(DownloaderConfig::APP_ID, 'downloaders_v2', '') === $savedBeforeFailure);
        assert(!str_contains((string)$store->getAppValue(DownloaderConfig::APP_ID, 'downloaders_v2', ''), 'replacement-secret-cleartext'));
    }

    public function testDecryptionFailureReturnsNoCredentialText(): void {
        $store = new DownloaderConfigTestMemoryConfig();
        $crypto = new DownloaderConfigTestCrypto();
        [$config] = $this->createConfig($store, $crypto);
        $config->save($this->enabledBackends(), 'aria2');
        $crypto->failDecrypt = true;

        try {
            $config->getBackend('aria2');
            throw new \Exception('Expected credential decryption to fail');
        } catch (RuntimeException $e) {
            assert(str_contains($e->getMessage(), 'Unable to decrypt downloader credentials'));
            assert(!str_contains($e->getMessage(), 'aria-secret-cleartext'));
        }
    }

    public function testInstanceIdentityChangesOnlyWithEndpointOrDownloadDirectory(): void {
        [$config] = $this->createConfig();
        $config->save($this->enabledBackends(), 'aria2');
        $original = $config->getBackend('aria2')['instanceId'];

        $config->save(['aria2' => ['secret' => 'rotated-secret']]);
        assert($config->getBackend('aria2')['instanceId'] === $original);

        $config->save(['aria2' => ['endpoint' => 'https://aria-other.example/rpc']]);
        $changed = $config->getBackend('aria2')['instanceId'];
        assert($changed !== $original);

        $config->save(['aria2' => ['endpoint' => 'https://aria.example/rpc']]);
        assert($config->getBackend('aria2')['instanceId'] === $original);

        $config->save(['aria2' => ['downloadDir' => '/downloads/aria2-alt']]);
        $alternateDirectory = $config->getBackend('aria2')['instanceId'];
        assert($alternateDirectory !== $original);

        $config->save(['aria2' => ['downloadDir' => '/downloads']]);
        assert($config->getBackend('aria2')['instanceId'] === $original);
    }
}

class DownloaderConfigTestMemoryConfig implements IConfig {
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

class DownloaderConfigTestCrypto implements ICrypto {
    public bool $failEncrypt = false;
    public bool $failDecrypt = false;

    public function encrypt(string $plainText, string $passphrase = ''): string {
        if ($this->failEncrypt) {
            throw new RuntimeException('Credential encryption failed');
        }

        return 'enc:' . base64_encode($plainText);
    }

    public function decrypt(string $cipherText, string $passphrase = ''): string {
        if ($this->failDecrypt || !str_starts_with($cipherText, 'enc:')) {
            throw new RuntimeException('Credential decryption failed');
        }

        $plainText = base64_decode(substr($cipherText, 4), true);
        if ($plainText === false) {
            throw new RuntimeException('Credential decryption failed');
        }

        return $plainText;
    }
}
