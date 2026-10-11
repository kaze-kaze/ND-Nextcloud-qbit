<?php

declare(strict_types=1);

namespace OCA\NdDownloader\BackgroundJob;

use OCA\NdDownloader\Service\TaskService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

class PollDownloadsJob extends TimedJob {
    public function __construct(ITimeFactory $time, private TaskService $tasks) {
        parent::__construct($time);
        $this->setInterval(60);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        $this->tasks->poll();
    }
}
