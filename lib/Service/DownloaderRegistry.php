<?php

declare(strict_types=1);

namespace OCA\NdDownloader\Service;

use InvalidArgumentException;
use OCA\NdDownloader\Downloader\Aria2Client;
use OCA\NdDownloader\Downloader\DownloaderInterface;
use OCA\NdDownloader\Downloader\QbittorrentClient;
use RuntimeException;

class DownloaderRegistry {
    public function __construct(private Aria2Client $aria2, private QbittorrentClient $qbittorrent, private DownloaderConfig $config) {
    }

    public function get(string $id): DownloaderInterface {
        $client = match ($id) {
            'aria2' => $this->aria2,
            'qbittorrent' => $this->qbittorrent,
            default => throw new InvalidArgumentException('Unsupported downloader'),
        };
        $settings = $this->config->getBackend($id);
        if (!$settings['enabled'] || !$settings['configured']) {
            throw new RuntimeException('Downloader is disabled or not configured');
        }
        return $client;
    }
}
