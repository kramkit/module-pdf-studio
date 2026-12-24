<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Console\Command;

use KramKit\PdfStudio\Model\Queue\Worker;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Work extends Command
{
    public function __construct(private Worker $worker, private State $state)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:pdf:work')
            ->setDescription('Expire old print jobs and process the next queued archive');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $status = $this->state->emulateAreaCode(Area::AREA_FRONTEND, fn() => $this->worker->run());
        $output->writeln('Print worker status ' . $status);
        return $status === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
