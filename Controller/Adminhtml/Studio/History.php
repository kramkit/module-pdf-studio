<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Studio;

class History extends Action
{
    protected function process(): array
    {
        return ['config' => $this->profiles->revision($this->number('id'), $this->number('revision'))];
    }
}
