<?php

declare(strict_types=1);

namespace OCA\NdDownloader\Controller;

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
        $response = new TemplateResponse('nddownloader', 'main', [], 'user');
        Util::addScript('nddownloader', 'delete-confirmation');
        Util::addScript('nddownloader', 'app');
        Util::addStyle('nddownloader', 'delete-confirmation');
        Util::addStyle('nddownloader', 'style');

        return $response;
    }
}
