<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Console\Command;

use KramKit\PdfStudio\Model\Invoice\Service;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Invoice extends Command
{
    public function __construct(
        private State $state,
        private Service $service,
        private InvoiceRepositoryInterface $invoices,
        private CreditmemoRepositoryInterface $creditmemos
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:pdf:invoice')
            ->setDescription('Generate a sample or check an enabled electronic invoice or credit note without delivering it')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'facturx, facturx_xml or xrechnung', 'facturx')
            ->addOption('invoice-id', null, InputOption::VALUE_REQUIRED, 'Magento invoice entity ID. Omit for a sample')
            ->addOption('creditmemo-id', null, InputOption::VALUE_REQUIRED, 'Magento credit memo entity ID')
            ->addOption('creditmemo-sample', null, InputOption::VALUE_NONE, 'Generate a synthetic credit note')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'New absolute output path outside the web root');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->state->emulateAreaCode(Area::AREA_FRONTEND, function () use ($input, $output) {
            $id = $input->getOption('invoice-id');
            $creditId = $input->getOption('creditmemo-id');
            $creditSample = $input->getOption('creditmemo-sample');
            if ((int)($id !== null) + (int)($creditId !== null) + (int)$creditSample > 1) {
                throw new \InvalidArgumentException('Choose one of --invoice-id, --creditmemo-id or --creditmemo-sample.');
            }
            $entityId = $id ?? $creditId;
            if ($entityId !== null && (!ctype_digit($entityId) || (int)$entityId < 1)) {
                throw new \InvalidArgumentException('Choose a positive entity ID.');
            }
            $format = (string)$input->getOption('format');
            $mime = $this->service->mime($format);
            $label = match (true) {
                $id !== null => 'Invoice',
                $creditId !== null => 'Credit note',
                $creditSample => 'Sample credit note',
                default => 'Sample'
            };
            $target = $input->getOption('output');
            if ($target === null && $entityId !== null) {
                $entity = $id !== null ? $this->invoices->get((int)$id) : $this->creditmemos->get((int)$creditId);
                $size = $this->service->checkSize($format, $entity);
                $output->writeln(sprintf('%s checked, %s, %d bytes, no original issued', $label, $mime, $size));
                return self::SUCCESS;
            }
            $bytes = match (true) {
                $id !== null => $this->service->export($format, $this->invoices->get((int)$id)),
                $creditId !== null => $this->service->export($format, $this->creditmemos->get((int)$creditId)),
                default => $this->service->example($format, null, $creditSample ? 'creditmemo' : 'invoice')
            };
            if ($target !== null) {
                $this->save($target, $bytes);
            }
            $output->writeln(sprintf('%s generated, %s, %d bytes%s', $label,
                $mime, strlen($bytes), $target === null ? ', no file written' : ''));
            return self::SUCCESS;
        });
    }

    private function save(string $target, string $bytes): void
    {
        $dir = realpath(dirname($target));
        $public = realpath(BP . '/pub');
        if (!str_starts_with($target, '/') || !$dir || !$public
            || str_starts_with($dir . '/', $public . '/') || str_starts_with($dir . '/', BP . '/')) {
            throw new \InvalidArgumentException('Use an absolute path in an existing private directory outside Magento.');
        }
        $old = umask(0077);
        try {
            $file = @fopen($target, 'xb');
        } finally {
            umask($old);
        }
        if (!$file) {
            throw new \RuntimeException('Choose a new file in a writable directory.');
        }
        try {
            if (fwrite($file, $bytes) !== strlen($bytes) || !fflush($file)) {
                throw new \RuntimeException('The output was incomplete.');
            }
        } catch (\Throwable $e) {
            unlink($target);
            throw $e;
        } finally {
            fclose($file);
        }
    }
}
