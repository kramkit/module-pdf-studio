<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Plugin;

use KramKit\PdfStudio\Model\Queue\Journal;
use KramKit\PdfStudio\Model\Queue\RenderContext;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Area;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Sales\Model\Order\Creditmemo;

class ExportLog
{
    public function __construct(
        private Journal $journal,
        private State $state,
        private RequestInterface $request,
        private Session $session,
        private EmailContext $email,
        private ?RenderContext $context = null
    ) {
    }

    public function aroundRender($subject, callable $proceed, string $type, array $entities): string
    {
        return $this->track($type, 'pdf', count($entities), fn() => $proceed($type, $entities),
            count($entities) === 1 ? reset($entities) : null);
    }

    public function aroundConsolidatedPick($subject, callable $proceed, array $orders): string
    {
        return $this->track('pickrun', 'bundle', count($orders), fn() => $proceed($orders));
    }

    public function aroundPreview($subject, callable $proceed, array $profile, ?object $entity): string
    {
        if (!$entity) {
            return $proceed($profile, null);
        }
        return $this->track($profile['type'], 'pdf', 1, fn() => $proceed($profile, $entity), $entity);
    }

    public function aroundExport($subject, callable $proceed, string $format, object $invoice, ?array $profile = null): string
    {
        return $this->track($invoice instanceof Creditmemo ? 'creditmemo' : 'invoice', $format, 1,
            fn() => $proceed($format, $invoice, $profile), $invoice);
    }

    private function track(string $kind, string $format, int $count, callable $generate, ?object $record = null): string
    {
        if ($this->journal->nested()) {
            return $generate();
        }
        try {
            $area = $this->state->getAreaCode();
        } catch (\Magento\Framework\Exception\LocalizedException) {
            $area = '';
        }
        $controller = method_exists($this->request, 'getControllerName') ? $this->request->getControllerName() : '';
        $channel = match (true) {
            $this->email->current() !== null => 'email',
            $area === Area::AREA_ADMINHTML && $controller === 'studio' => 'preview',
            $area === Area::AREA_ADMINHTML => 'admin',
            in_array($area, [Area::AREA_GRAPHQL, Area::AREA_WEBAPI_REST], true) => 'account',
            PHP_SAPI === 'cli' => 'cli',
            $controller === 'account' => 'account',
            default => 'storefront'
        };
        $info = [
            'kind' => $kind, 'format' => $format, 'total' => $count,
            'owner_id' => $area === Area::AREA_ADMINHTML ? (int)$this->session->getUser()?->getId() : 0
        ];
        if ($record && isset(\KramKit\PdfStudio\Model\Profile\Schema::TYPES[$kind])
            && (int)$record->getId() > 0 && (int)$record->getStoreId() > 0) {
            $info += ['record_id' => (int)$record->getId(), 'store_id' => (int)$record->getStoreId()];
        }
        $this->context?->begin();
        try {
            $bytes = $this->journal->scoped($generate);
        } catch (\Throwable $error) {
            $this->journal->record($info + ($this->context?->finish() ?? []), 'failed', $channel);
            throw $error;
        }
        $this->journal->record($info + ['bytes' => strlen($bytes)] + ($this->context?->finish() ?? []), 'generated', $channel);
        return $bytes;
    }
}
