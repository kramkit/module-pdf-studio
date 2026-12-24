<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Plugin;

use KramKit\PdfStudio\Model\Queue\Journal;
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
        private EmailContext $email
    ) {
    }

    public function aroundRender($subject, callable $proceed, string $type, array $entities): string
    {
        return $this->track($type, 'pdf', count($entities), fn() => $proceed($type, $entities));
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
        return $this->track($profile['type'], 'pdf', 1, fn() => $proceed($profile, $entity));
    }

    public function aroundExport($subject, callable $proceed, string $format, object $invoice, ?array $profile = null): string
    {
        return $this->track($invoice instanceof Creditmemo ? 'creditmemo' : 'invoice', $format, 1,
            fn() => $proceed($format, $invoice, $profile));
    }

    private function track(string $kind, string $format, int $count, callable $generate): string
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
            PHP_SAPI === 'cli' => 'cli',
            $controller === 'account' => 'account',
            default => 'storefront'
        };
        $info = [
            'kind' => $kind, 'format' => $format, 'total' => $count,
            'owner_id' => $area === Area::AREA_ADMINHTML ? (int)$this->session->getUser()?->getId() : 0
        ];
        try {
            $bytes = $this->journal->scoped($generate);
        } catch (\Throwable $error) {
            $this->journal->record($info, 'failed', $channel);
            throw $error;
        }
        $this->journal->record($info + ['bytes' => strlen($bytes)], 'generated', $channel);
        return $bytes;
    }
}
