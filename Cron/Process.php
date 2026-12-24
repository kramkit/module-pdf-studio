<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Cron;

use KramKit\PdfStudio\Model\Queue\Worker;

class Process
{
    public function __construct(private Worker $worker)
    {
    }

    public function execute(): void
    {
        $this->worker->run();
    }
}
