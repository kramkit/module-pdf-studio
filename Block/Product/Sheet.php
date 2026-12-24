<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Block\Product;

use KramKit\PdfStudio\Model\ProductAccess;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\Template;

class Sheet extends Template
{
    public function __construct(
        Template\Context $context,
        private Registry $registry,
        private ProductAccess $access,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function downloadUrl(): ?string
    {
        $product = $this->registry->registry('current_product');
        if (!$product || !$this->access->allows($product)) {
            return null;
        }
        return $this->getUrl('kkpdf/product/download', ['id' => (int)$product->getId()]);
    }
}
