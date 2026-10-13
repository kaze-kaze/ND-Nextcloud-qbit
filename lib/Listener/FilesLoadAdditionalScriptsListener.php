<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Listener;

use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserSession;
use OCP\Util;

/**
 * Injects ND Downloader shortcut scripts and styles into Nextcloud Files app.
 *
 * @template-implements IEventListener<LoadAdditionalScriptsEvent>
 */
class FilesLoadAdditionalScriptsListener implements IEventListener {
    public function __construct(
        private IUserSession $userSession,
    ) {
    }

    public function handle(Event $event): void {
        if (!($event instanceof LoadAdditionalScriptsEvent)) {
            return;
        }

        if (!$this->userSession->isLoggedIn()) {
            return;
        }

        Util::addScript('nddownloader_qbit', 'delete-confirmation');
        Util::addScript('nddownloader_qbit', 'files-menu');
        Util::addStyle('nddownloader_qbit', 'delete-confirmation');
        Util::addStyle('nddownloader_qbit', 'files-menu');
    }
}
