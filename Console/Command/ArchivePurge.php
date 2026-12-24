<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Console\Command;

use KramKit\PdfStudio\Model\Archive\Originals;
use KramKit\PdfStudio\Model\Archive\Unavailable;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ArchivePurge extends Command
{
    public function __construct(private Originals $archive)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:pdf:archive:purge')
            ->setDescription('Purge the encrypted original for one invoice and store')
            ->addArgument('invoice-id', InputArgument::REQUIRED, 'Magento invoice entity ID')
            ->addArgument('store-id', InputArgument::REQUIRED, 'Magento store view ID')
            ->addOption('confirm', null, InputOption::VALUE_NONE, 'Permanently remove this original from the archive');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $invoiceId = filter_var($input->getArgument('invoice-id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 4294967295]
        ]);
        $storeId = filter_var($input->getArgument('store-id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535]
        ]);
        if ($invoiceId === false || $storeId === false) {
            $output->writeln('Enter a valid invoice entity ID and store view ID.');
            return self::INVALID;
        }
        if (!$input->getOption('confirm')) {
            $output->writeln('Use --confirm to permanently purge this original and prevent reissuing it.');
            return self::INVALID;
        }
        try {
            if (!$this->archive->purge($storeId, $invoiceId)) {
                $output->writeln('No unpurged original exists for this invoice and store.');
                return self::FAILURE;
            }
        } catch (Unavailable $exception) {
            $output->writeln($exception->getMessage());
            return self::FAILURE;
        }
        $output->writeln('Purged the original invoice PDF.');
        return self::SUCCESS;
    }
}
