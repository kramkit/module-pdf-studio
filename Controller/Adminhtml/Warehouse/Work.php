<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Warehouse;

use KramKit\PdfStudio\Model\Warehouse\Inventory;
use KramKit\PdfStudio\Model\Warehouse\PrintList;
use KramKit\PdfStudio\Model\Warehouse\Run;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Work extends Action implements HttpPostActionInterface
{
    private const SESSION = 'kramkit_pdf_warehouse_run';

    public function __construct(
        Context $context,
        private Inventory $inventory,
        private Run $run,
        private PrintList $print,
        private Session $session,
        private LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $mode = $this->field('mode');
            if ($mode === 'print') {
                return $this->resultFactory->create(ResultFactory::TYPE_RAW)
                    ->setHeader('Cache-Control', 'private, no-store', true)
                    ->setHeader('Content-Type', 'application/pdf', true)
                    ->setHeader('Content-Disposition', 'inline; filename="warehouse-pick-list.pdf"', true)
                    ->setContents($this->print->render($this->saved()['plan']));
            }
            $result = match ($mode) {
                'options' => $this->inventory->options($this->store()),
                'plan' => $this->plan(),
                'scan' => $this->scan(),
                default => throw new LocalizedException(__('Choose a warehouse action.'))
            };
        } catch (LocalizedException $e) {
            $result = ['error' => $e->getMessage()];
        } catch (\Throwable $e) {
            $this->logger->error('Warehouse work failed.', ['exception' => $e]);
            $result = ['error' => (string)__('The warehouse action could not finish. Check the store log.')];
        }
        return $this->resultFactory->create(ResultFactory::TYPE_JSON)->setHeader('Cache-Control', 'private, no-store', true)
            ->setHttpResponseCode(isset($result['error']) ? 422 : 200)->setData($result);
    }

    private function plan(): array
    {
        $plan = $this->run->plan($this->store(), $this->field('source'), $this->field('numbers'), [
            'zone' => $this->field('zone'), 'aisle' => $this->field('aisle'),
            'bin' => $this->field('bin'), 'barcode' => $this->field('barcode')
        ]);
        $result = ['plan' => $plan, 'token' => bin2hex(random_bytes(24))];
        $this->session->setData(self::SESSION, $result);
        return $result;
    }

    private function scan(): array
    {
        $data = $this->saved();
        $update = Run::scan($data['plan'], $this->field('order'), $this->field('code'), $this->field('quantity'));
        $this->session->setData(self::SESSION, $data);
        return $update;
    }

    private function saved(): array
    {
        $saved = $this->session->getData(self::SESSION);
        if (!is_array($saved) || !hash_equals($saved['token'], $this->field('token'))) {
            throw new LocalizedException(__('Build the current warehouse plan before packing or printing.'));
        }
        return $saved;
    }

    private function store(): int
    {
        $store = filter_var($this->field('store_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($store === false) {
            throw new LocalizedException(__('Choose an active store view.'));
        }
        return $store;
    }

    private function field(string $name): string
    {
        $value = $this->getRequest()->getPostValue($name, '');
        if (!is_scalar($value)) {
            throw new LocalizedException(__('Check the value for %1.', $name));
        }
        return (string)$value;
    }
}
