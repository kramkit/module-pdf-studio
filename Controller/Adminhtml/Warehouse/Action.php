<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Warehouse;

abstract class Action extends \Magento\Backend\App\Action
{
    public const ADMIN_RESOURCE = 'KramKit_PdfStudio::warehouse';

    protected function _isAllowed(): bool
    {
        return parent::_isAllowed()
            && $this->_authorization->isAllowed('Magento_Sales::actions_view')
            && $this->_authorization->isAllowed('KramKit_PdfStudio::print');
    }
}
