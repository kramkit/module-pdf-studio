<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Console\Command;

use KramKit\PdfStudio\Model\Printing\Repository;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class PrintStatus extends Command
{
    public function __construct(private Repository $jobs)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:pdf:print:status')
            ->setDescription('List recent automatic printer handoffs')
            ->addOption('job', null, InputOption::VALUE_REQUIRED, 'Show one automatic print job');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = $input->getOption('job');
        if ($id !== null && (!is_string($id) || !ctype_digit($id) || (int)$id < 1)) {
            $output->writeln('Enter a positive job ID.');
            return self::FAILURE;
        }
        $rows = $this->jobs->listing($id === null ? null : (int)$id);
        if (!$rows) {
            $output->writeln('No automatic print jobs found.');
            return self::SUCCESS;
        }
        (new Table($output))->setHeaders(['Job', 'Store', 'Record', 'Event', 'Document', 'Transport', 'Printer',
            'Status', 'Attempts', 'Reason', 'Destination ID', 'Updated UTC'])->setRows($rows)->render();
        return self::SUCCESS;
    }
}
