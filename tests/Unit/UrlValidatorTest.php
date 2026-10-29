<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Tests\Unit;

use InvalidArgumentException;
use OCA\NdDownloaderQbit\Service\TaskInputService;
use OCA\NdDownloaderQbit\Service\UrlValidator;
use OCA\NdDownloaderQbit\Tests\Support\TestTempManager;
use OCA\NdDownloaderQbit\Tests\Support\TestRemoteHostValidator;
use OCP\Http\Client\IClientService;
use OCP\IConfig;

class UrlValidatorTest {
    private function createConfig(array $appValues = []): IConfig {
        return new class($appValues) implements IConfig {
            private array $values;
            public function __construct(array $values) { $this->values = $values; }
            public function getAppValue(string $app, string $key, $default = null) {
                return $this->values[$key] ?? $default;
            }
            public function setAppValue(string $app, string $key, $value) {
                $this->values[$key] = $value;
            }
            public function deleteAppValue(string $app, string $key) {
                unset($this->values[$key]);
            }
            public function getSystemValue(string $key, $default = null) {
                return $default;
            }
        };
    }

    public function testAcceptsValidPublicHttpUrl(): void {
        $validator = new UrlValidator($this->createConfig());
        $validator->validate('https://www.gnu.org/licenses/agpl-3.0.html');
        // No exception thrown
    }

    public function testAcceptsValidMagnetLink(): void {
        $validator = new UrlValidator($this->createConfig());
        $validator->validate('magnet:?xt=urn:btih:d6b0c42e3f0f9608d08c5e6d6288bb7d0a2f77b7&dn=sample');
        // No exception thrown
    }

    public function testRejectsEmptyUrl(): void {
        $validator = new UrlValidator($this->createConfig());
        try {
            $validator->validate('');
            throw new \Exception('Expected InvalidArgumentException was not thrown');
        } catch (InvalidArgumentException $e) {
            assert(str_contains($e->getMessage(), 'URL cannot be empty'));
        }
    }

    public function testRejectsUnsupportedScheme(): void {
        $validator = new UrlValidator($this->createConfig());
        try {
            $validator->validate('file:///etc/passwd');
            throw new \Exception('Expected InvalidArgumentException was not thrown');
        } catch (InvalidArgumentException $e) {
            assert(str_contains($e->getMessage(), 'Unsupported URL scheme'));
        }
    }

    public function testBlocksLocalhostAndLoopback(): void {
        $validator = new UrlValidator($this->createConfig());

        $blocked = [
            'http://localhost/admin',
            'http://127.0.0.1:8080/secret',
            'http://app.localhost/test',
        ];

        foreach ($blocked as $url) {
            try {
                $validator->validate($url);
                throw new \Exception("Expected {$url} to be blocked");
            } catch (InvalidArgumentException $e) {
                // Expected
            }
        }
    }

    public function testBlocksCloudMetadataEndpoints(): void {
        $validator = new UrlValidator($this->createConfig(['allow_private_network' => 'yes']));

        $blocked = [
            'http://169.254.169.254/latest/meta-data/',
            'http://metadata.google.internal/computeMetadata/v1/',
            'http://instance-data/latest/meta-data/',
        ];

        foreach ($blocked as $url) {
            try {
                $validator->validate($url);
                throw new \Exception("Expected {$url} to be blocked even with private networks enabled");
            } catch (InvalidArgumentException $e) {
                // Expected
            }
        }
    }

    public function testBlocksPrivateSubnetsWhenDisabled(): void {
        $validator = new UrlValidator($this->createConfig(['allow_private_network' => 'no']));

        $privateUrls = [
            'http://10.0.0.5/file.iso',
            'http://192.168.1.100/backup.tar.gz',
            'http://172.16.0.10/database.sql',
        ];

        foreach ($privateUrls as $url) {
            try {
                $validator->validate($url);
                throw new \Exception("Expected {$url} to be blocked when private networks disabled");
            } catch (InvalidArgumentException $e) {
                assert(str_contains($e->getMessage(), 'Private network address blocked'));
            }
        }
    }

    public function testEnforcesDomainAllowlist(): void {
        $config = $this->createConfig([
            'domain_allowlist' => '*.archive.org, debian.org',
        ]);
        $validator = new UrlValidator($config);

        // Allowed
        $validator->validate('https://archive.org/details/test');
        $validator->validate('https://ia800100.us.archive.org/test.iso');
        $validator->validate('https://debian.org/dist/iso');

        // Blocked
        try {
            $validator->validate('https://example.com/test.zip');
            throw new \Exception('Expected example.com to be blocked by allowlist');
        } catch (InvalidArgumentException $e) {
            assert(str_contains($e->getMessage(), 'allowlist'));
        }
    }

    /** Equivalent literal spellings must receive the same policy decision without DNS or HTTP. */
    private function ipv4Forms(string $ip): array {
        $words = array_values(unpack('n2', inet_pton($ip)));
        $hex = sprintf('%x:%x', ...$words);
        return [
            $ip,
            '::ffff:' . $ip,
            '::ffff:' . $hex,
            '0:0:0:0:0:ffff:' . $ip,
            '0:0:0:0:0:ffff:' . $hex,
            sprintf('0000:0000:0000:0000:0000:FFFF:%04X:%04X', ...$words),
        ];
    }

    private function ipUrl(string $ip): string {
        return 'http://' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . '/fixture';
    }

    private function assertIpBlocked(UrlValidator $validator, string $ip): void {
        try {
            $validator->validate($this->ipUrl($ip));
        } catch (InvalidArgumentException) {
            return;
        }
        throw new \RuntimeException('Restricted address accepted: ' . $ip);
    }

    public function testMappedLoopbackAndMetadataAreBlockedRegardlessOfPrivatePolicy(): void {
        foreach ([false, true] as $allowPrivate) {
            $validator = new UrlValidator($this->createConfig([
                'downloaders_v2' => json_encode(['allowPrivateNetwork' => $allowPrivate], JSON_THROW_ON_ERROR),
            ]));
            foreach (['127.0.0.1', '127.255.255.255', '0.0.0.0', '0.1.2.3', '169.254.169.254', '169.254.255.255'] as $ip) {
                foreach ($this->ipv4Forms($ip) as $form) {
                    $this->assertIpBlocked($validator, $form);
                }
            }
        }
    }

    public function testMappedPrivateAddressesFollowThePrivateNetworkPolicy(): void {
        foreach ([false, true] as $allowPrivate) {
            $validator = new UrlValidator($this->createConfig(['allow_private_network' => $allowPrivate ? 'yes' : 'no']));
            foreach (['10.0.0.1', '172.16.0.1', '172.31.255.255', '192.168.1.2'] as $ip) {
                foreach ($this->ipv4Forms($ip) as $form) {
                    if ($allowPrivate) {
                        $validator->validate($this->ipUrl($form));
                    } else {
                        $this->assertIpBlocked($validator, $form);
                    }
                }
            }
        }
    }

    public function testCarrierGradeNatRangeIsPrivateIncludingBothBoundaries(): void {
        $blocked = new UrlValidator($this->createConfig());
        $allowed = new UrlValidator($this->createConfig([
            'downloaders_v2' => '{"allowPrivateNetwork":true}',
        ]));
        foreach (['100.64.0.0', '100.64.0.1', '100.100.100.100', '100.127.255.255'] as $ip) {
            foreach ($this->ipv4Forms($ip) as $form) {
                $this->assertIpBlocked($blocked, $form);
                $allowed->validate($this->ipUrl($form));
            }
        }
        foreach (['100.63.255.255', '100.128.0.0'] as $ip) {
            foreach ($this->ipv4Forms($ip) as $form) {
                $blocked->validate($this->ipUrl($form));
            }
        }
    }

    public function testPublicMappedIpv4AndNativeIpv6RemainAllowed(): void {
        $validator = new UrlValidator($this->createConfig());
        foreach (['8.8.8.8', '1.1.1.1', '172.15.255.255', '172.32.0.0'] as $ip) {
            foreach ($this->ipv4Forms($ip) as $form) {
                $validator->validate($this->ipUrl($form));
            }
        }
        $validator->validate($this->ipUrl('2606:4700:4700::1111'));
    }

    public function testNonUnicastAddressesAreAlwaysBlockedInBothFamilies(): void {
        $validator = new UrlValidator($this->createConfig(['allow_private_network' => 'yes']));
        foreach (['224.0.0.0', '239.255.255.255', '240.0.0.0', '255.255.255.255'] as $ip) {
            foreach ($this->ipv4Forms($ip) as $form) {
                $this->assertIpBlocked($validator, $form);
            }
        }
        foreach (['ff02::1', 'ff0e::1', 'ffff::1', '::1', '::', 'fe80::1'] as $ip) {
            $this->assertIpBlocked($validator, $ip);
        }
    }

    public function testBlockedMappedUrlsNeverReachTorrentFetchForEitherBackend(): void {
        $clients = new class implements IClientService {
            public int $calls = 0;
            public function newClient() {
                $this->calls++;
                throw new \LogicException('No HTTP request is permitted in this test');
            }
        };
        $inputs = new TaskInputService(new UrlValidator($this->createConfig()), $clients, new TestTempManager(), new TestRemoteHostValidator());
        foreach (['aria2', 'qbittorrent'] as $backend) {
            foreach (['0:0:0:0:0:ffff:7f00:1', '0:0:0:0:0:ffff:a9fe:a9fe', '100.64.0.1'] as $ip) {
                try {
                    $inputs->prepare(['kind' => 'url', 'url' => $this->ipUrl($ip)], $backend);
                    throw new \RuntimeException('Blocked source passed preparation for ' . $backend);
                } catch (InvalidArgumentException) {
                    assert($clients->calls === 0, 'Blocked source must be rejected before any HTTP client is created');
                }
            }
        }
    }

    public function testEnforcesDomainDenylist(): void {
        $config = $this->createConfig([
            'domain_denylist' => 'malicious.com, *.internal.net',
        ]);
        $validator = new UrlValidator($config);

        // Allowed
        $validator->validate('https://gnu.org/licenses');

        // Blocked
        try {
            $validator->validate('https://malicious.com/virus.exe');
            throw new \Exception('Expected malicious.com to be blocked by denylist');
        } catch (InvalidArgumentException $e) {
            assert(str_contains($e->getMessage(), 'denylist'));
        }
    }
}
