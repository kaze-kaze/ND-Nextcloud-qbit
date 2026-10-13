<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\BackgroundJob;

use OCA\NdDownloaderQbit\Service\TaskService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

class ImportTaskJob extends QueuedJob {
    public function __construct(ITimeFactory $time, private TaskService $tasks) {
        parent::__construct($time);
    }

    protected function run($argument): void {
        if (is_array($argument) && isset($argument['taskId']) && is_string($argument['taskId'])) {
            $this->tasks->process($argument['taskId']);
        }
    }
}
