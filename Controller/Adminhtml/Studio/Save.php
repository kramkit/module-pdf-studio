<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Studio;

use Magento\Framework\Exception\LocalizedException;

class Save extends Action
{
    protected function process(): array
    {
        $mode = $this->field('mode');
        if ($mode !== 'draft' && !$this->_authorization->isAllowed('KramKit_PdfStudio::publish')) {
            throw new LocalizedException(__('You do not have permission to change published profiles.'));
        }
        $profile = $this->profiles->save(
            $this->number('id'),
            $this->number('revision'),
            $this->schema->decode($this->field('config')),
            $mode,
            (string)$this->_auth->getUser()->getUserName()
        );
        return ['profile' => $profile];
    }
}
