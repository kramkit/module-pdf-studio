<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Console\Command;

use KramKit\PdfStudio\Model\Archive\ElectronicOriginals;
use KramKit\PdfStudio\Model\Archive\Unavailable;
use KramKit\PdfStudio\Model\Invoice\Service;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ElectronicExport extends Command
{
    public function __construct(private ElectronicOriginals $archive)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:pdf:archive:electronic')
            ->setDescription('Export or purge one archived electronic document')
            ->addArgument('type', InputArgument::REQUIRED, 'invoice or creditmemo')
            ->addArgument('entity-id', InputArgument::REQUIRED, 'Magento invoice or credit memo entity ID')
            ->addArgument('store-id', InputArgument::REQUIRED, 'Magento store view ID')
            ->addArgument('format', InputArgument::REQUIRED, 'facturx, facturx_xml or xrechnung')
            ->addArgument('file', InputArgument::OPTIONAL, 'Unused output path in a private directory')
            ->addOption('purge', null, InputOption::VALUE_NONE, 'Purge this original, including both Factur-X formats when applicable')
            ->addOption('confirm', null, InputOption::VALUE_NONE, 'Confirm permanent removal');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $type = (string)$input->getArgument('type');
        $format = (string)$input->getArgument('format');
        $id = filter_var($input->getArgument('entity-id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 4294967295]
        ]);
        $store = filter_var($input->getArgument('store-id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535]
        ]);
        if (!in_array($type, ['invoice', 'creditmemo'], true) || $id === false || $store === false || !isset(Service::FORMATS[$format])) {
            $output->writeln('Enter a supported entity type, entity ID, store view ID and format.');
            return self::INVALID;
        }
        $path = (string)$input->getArgument('file');
        try {
            if ($input->getOption('purge')) {
                if (!$input->getOption('confirm') || $path !== '') {
                    $output->writeln('Use --purge --confirm without an output path to permanently remove the original.');
                    return self::INVALID;
                }
                if (!$this->archive->purge($type, $id, $store, $format)) {
                    $output->writeln('No unpurged electronic original exists for this document, store and format.');
                    return self::FAILURE;
                }
                $output->writeln('Purged the electronic original.');
                return self::SUCCESS;
            }
            if ($input->getOption('confirm') || $path === '' || str_contains($path, "\0")) {
                $output->writeln('Choose an unused output path in an existing private directory.');
                return self::INVALID;
            }
            $directory = realpath(dirname($path));
            if (!$directory || !is_dir($directory) || $this->publicPath($directory)) {
                $output->writeln('Choose an existing private directory outside the public web directory.');
                return self::INVALID;
            }
            $bytes = $this->archive->export($type, $id, $store, $format);
        } catch (Unavailable $error) {
            $output->writeln($error->getMessage());
            return self::FAILURE;
        }
        $target = $directory . DIRECTORY_SEPARATOR . basename($path);
        $mask = umask(0077);
        try {
            $handle = @fopen($target, 'xb');
        } finally {
            umask($mask);
        }
        if (!$handle) {
            $output->writeln('Could not create the file. Choose a writable directory and an unused filename.');
            return self::FAILURE;
        }
        $written = @fwrite($handle, $bytes);
        $closed = @fclose($handle);
        if ($written !== strlen($bytes) || !$closed) {
            $output->writeln(@unlink($target) ? 'Could not write the electronic original.'
                : 'Could not write the electronic original. Remove the incomplete output file.');
            return self::FAILURE;
        }
        $output->writeln('Exported the electronic original.');
        return self::SUCCESS;
    }

    private function publicPath(string $directory): bool
    {
        $public = defined('BP') ? realpath(BP . '/pub') : false;
        return $public && ($directory === $public || str_starts_with($directory . DIRECTORY_SEPARATOR, $public . DIRECTORY_SEPARATOR));
    }
}
