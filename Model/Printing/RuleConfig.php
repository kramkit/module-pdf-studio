<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Printing;

use Magento\Framework\App\Config\Value;

class RuleConfig extends Value
{
    public function beforeSave()
    {
        Rules::parse((string)$this->getValue());
        return parent::beforeSave();
    }
}
