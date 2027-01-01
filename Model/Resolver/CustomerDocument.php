<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Resolver;

use KramKit\PdfStudio\Api\CustomerDocumentInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;

class CustomerDocument implements ResolverInterface
{
    public function __construct(private CustomerDocumentInterface $documents)
    {
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null): string
    {
        try {
            return $this->documents->download(
                strtolower($args['type']), $args['entity_id'], strtolower($args['format'] ?? 'PDF')
            );
        } catch (NoSuchEntityException) {
            throw new GraphQlNoSuchEntityException(__('The requested document is unavailable.'));
        }
    }
}
