<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Printing;

use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Source;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Psr\Log\LoggerInterface;

class Worker
{
    private const MAX_PDF_BYTES = 8388608;

    public function __construct(
        private Repository $jobs,
        private Rules $rules,
        private Source $source,
        private Documents $documents,
        private Dispatcher $dispatcher,
        private State $state,
        private LoggerInterface $logger
    ) {
    }

    public function run(): string
    {
        return $this->jobs->process($this->print(...));
    }

    private function print(array $job): string
    {
        $from = 'rendering';
        try {
            $event = Rules::EVENTS[$job['event']] ?? [];
            if (!$event || !in_array($job['document'], array_slice($event, 1), true)) {
                return $this->jobs->complete($job, $from, 'failed', 'invalid_event');
            }
            $store = (int)$job['store_id'];
            $record = $this->source->load($event[0], (int)$job['record_id'], $store);
            $order = $event[0] === 'order' ? $record : $record->getOrder();
            if (!$order || (int)$record->getStoreId() !== $store || (int)$order->getStoreId() !== $store) {
                return $this->jobs->complete($job, $from, 'cancelled', 'record_scope_changed');
            }
            $group = (int)$order->getCustomerGroupId();
            if (!$this->rules->permits($job, $group)) {
                return $this->jobs->complete($job, $from, 'cancelled', 'rule_disabled');
            }
            $pdf = $this->state->emulateAreaCode(Area::AREA_FRONTEND, fn() => $this->documents->render($job['document'], [$record]));
            if (!str_starts_with($pdf, '%PDF-') || strlen($pdf) > self::MAX_PDF_BYTES) {
                return $this->jobs->complete($job, $from, 'failed', 'invalid_pdf');
            }
            if (!$this->rules->permits($job, $group)) {
                return $this->jobs->complete($job, $from, 'cancelled', 'rule_disabled');
            }
            if (!$this->jobs->sending($job)) {
                return 'changed';
            }
            $from = 'sending';
            [$status, $reason, $reference] = $this->dispatcher->send($job, $pdf);
            return $this->jobs->complete($job, $from, $status, $reason, $reference);
        } catch (\Throwable $error) {
            $this->logger->warning('PDF Studio automatic print job failed.', [
                'job' => (int)$job['job_id'], 'state' => $from, 'error_type' => $error::class
            ]);
            return $from === 'sending' ? $this->jobs->complete($job, $from, 'uncertain', 'handoff_interrupted')
                : $this->jobs->complete($job, $from, 'retry', 'render_failed');
        }
    }
}
