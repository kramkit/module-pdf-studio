<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Console\Command;

use KramKit\PdfStudio\Model\Archive\Originals;
use KramKit\PdfStudio\Model\Archive\Unavailable;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ArchiveExport extends Command
{
    public function __construct(private Originals $archive)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:pdf:archive:export')
            ->setDescription('Export an original invoice PDF to a new private file')
            ->addArgument('invoice-id', InputArgument::REQUIRED, 'Magento invoice entity ID')
            ->addArgument('store-id', InputArgument::REQUIRED, 'Magento store view ID')
            ->addArgument('file', InputArgument::REQUIRED, 'New PDF path in an existing private directory');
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
        try {
            $bytes = $this->archive->export($storeId, $invoiceId);
        } catch (Unavailable $exception) {
            $output->writeln($exception->getMessage());
            return self::FAILURE;
        }
        $path = (string)$input->getArgument('file');
        $directory = $path !== '' && !str_contains($path, "\0") ? realpath(dirname($path)) : false;
        if ($directory === false || !is_dir($directory)) {
            $output->writeln('Choose a new file in an existing private directory.');
            return self::INVALID;
        }
        $target = $directory . DIRECTORY_SEPARATOR . basename($path);
        $mask = umask(0077);
        try {
            $file = @fopen($target, 'xb');
        } finally {
            umask($mask);
        }
        if (!$file) {
            $output->writeln('Could not create the file. Choose a writable directory and an unused filename.');
            return self::FAILURE;
        }
        $written = @fwrite($file, $bytes);
        $closed = @fclose($file);
        if ($written !== strlen($bytes) || !$closed) {
            $output->writeln(@unlink($target)
                ? 'Could not write the invoice original.'
                : 'Could not write the invoice original. Remove the incomplete file from the output path.');
            return self::FAILURE;
        }
        $output->writeln('Exported the original invoice PDF.');
        return self::SUCCESS;
    }
}
