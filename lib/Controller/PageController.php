<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\Util;

class PageController extends Controller {
    public function __construct(string $appName, IRequest $request) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(): TemplateResponse {
        $response = new TemplateResponse('nddownloader_qbit', 'main', [], 'user');
        Util::addScript('nddownloader_qbit', 'delete-confirmation');
        Util::addScript('nddownloader_qbit', 'app');
        Util::addStyle('nddownloader_qbit', 'delete-confirmation');
        Util::addStyle('nddownloader_qbit', 'style');

        return $response;
    }
}
