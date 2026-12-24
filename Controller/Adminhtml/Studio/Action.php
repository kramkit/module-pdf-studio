<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Studio;

use KramKit\PdfStudio\Model\Profile\Repository;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

abstract class Action extends \Magento\Backend\App\Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PdfStudio::edit';

    public function __construct(
        Context $context,
        protected Repository $profiles,
        protected Schema $schema,
        protected LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    abstract protected function process();

    public function execute()
    {
        try {
            $result = $this->process();
            if (!is_array($result)) {
                return $result;
            }
        } catch (LocalizedException $e) {
            $result = ['error' => $e->getMessage()];
        } catch (\Throwable $e) {
            $this->logger->error('PDF Studio action failed.', ['exception' => $e]);
            $result = ['error' => (string)__('Unable to complete this operation. Check the store log.')];
        }
        return $this->resultFactory->create(ResultFactory::TYPE_JSON)
            ->setHeader('Cache-Control', 'private, no-store', true)
            ->setHttpResponseCode(isset($result['error']) ? 422 : 200)->setData($result);
    }

    protected function field(string $key): string
    {
        $value = $this->getRequest()->getPostValue($key, '');
        if (!is_scalar($value)) {
            throw new LocalizedException(__('Invalid value in %1.', $key));
        }
        return (string)$value;
    }

    protected function number(string $key): int
    {
        $value = $this->field($key);
        if (!ctype_digit($value)) {
            throw new LocalizedException(__('Check the record ID and revision.'));
        }
        return (int)$value;
    }
}
