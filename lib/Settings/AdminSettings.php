<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Settings;

use OCA\NdDownloaderQbit\Service\DownloaderConfig;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Settings\ISettings;
use OCP\Util;

class AdminSettings implements ISettings {
    public function __construct(private DownloaderConfig $config) {
    }

    public function getForm(): TemplateResponse {
        $response = new TemplateResponse('nddownloader_qbit', 'admin', [
            'settings' => $this->config->getSettings(true),
        ], '');
        Util::addScript('nddownloader_qbit', 'admin-settings');
        Util::addStyle('nddownloader_qbit', 'style');

        return $response;
    }

    public function getSection(): string {
        return 'additional';
    }

    public function getPriority(): int {
        return 50;
    }
}
