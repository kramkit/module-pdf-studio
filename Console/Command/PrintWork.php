<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Console\Command;

use KramKit\PdfStudio\Model\Printing\Repository;
use KramKit\PdfStudio\Model\Printing\Worker;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class PrintWork extends Command
{
    public function __construct(private Worker $worker, private Repository $jobs)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:pdf:print:work')
            ->setDescription('Send the next eligible automatic print job')
            ->addOption('retry', null, InputOption::VALUE_REQUIRED, 'Requeue a failed job ID without sending it now');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $retry = $input->getOption('retry');
        if ($retry !== null) {
            if (!is_string($retry) || !ctype_digit($retry) || (int)$retry < 1 || !$this->jobs->retry((int)$retry)) {
                $output->writeln('Choose a failed automatic print job. Uncertain handoffs are excluded from retry.');
                return self::FAILURE;
            }
            $output->writeln('Automatic print job queued.');
            return self::SUCCESS;
        }
        $status = $this->worker->run();
        $output->writeln('Automatic print worker status ' . $status);
        return in_array($status, ['failed', 'uncertain'], true) ? self::FAILURE : self::SUCCESS;
    }
}
