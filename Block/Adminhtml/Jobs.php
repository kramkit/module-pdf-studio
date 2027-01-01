<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Block\Adminhtml;

use KramKit\PdfStudio\Model\Queue\Access;
use KramKit\PdfStudio\Model\Queue\DocumentCenter;
use KramKit\PdfStudio\Model\Queue\History;
use KramKit\PdfStudio\Model\Queue\Policy;
use KramKit\PdfStudio\Model\Queue\Repository;
use KramKit\PdfStudio\Model\Queue\Selection;
use KramKit\PdfStudio\Model\Invoice\Service;
use KramKit\PdfStudio\Model\Settings;
use Magento\Backend\Block\Template;

class Jobs extends Template
{
    public function __construct(
        Template\Context $context,
        private Selection $selection,
        private Access $access,
        private Repository $jobs,
        private History $history,
        private DocumentCenter $center,
        private Settings $settings,
        private \KramKit\PdfStudio\Model\Printing\Repository $destinations,
        private \Magento\Framework\AuthorizationInterface $authorization,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function viewData(): array
    {
        $owner = $this->access->owner();
        $filters = $this->history->filters();
        $plan = $this->selection->plan();
        $choices = $stores = [];
        foreach (Policy::GROUPS[$plan['origin'] ?? ''] ?? [] as $type) {
            foreach (Policy::formats($type) as $format => $label) {
                if (isset(Service::FORMATS[$format]) && ($plan['creditIssue'] || array_filter(
                    $plan['scopes'],
                    fn($id) => !$this->settings->invoice('admin', $format, $id, $type)
                ))) {
                    continue;
                }
                if ($this->access->permits($type, $format)) {
                    $choices[$type][$format] = $label;
                }
            }
        }
        if (($plan['origin'] ?? '') === 'product') {
            foreach ($this->_storeManager->getStores() as $id => $store) {
                if ($store->isActive() && $this->settings->enabled((int)$id)) {
                    $stores[$id] = $store->getName() . ' (' . $store->getCode() . ')';
                }
            }
            $plan['store'] = $plan['store'] ?: (int)$this->_storeManager->getDefaultStoreView()->getId();
        }
        $pages = [];
        foreach (['jobs_page', 'events_page'] as $name) {
            $pages[$name] = max(1, min(100000, (int)$this->getRequest()->getParam($name)));
        }
        $jobs = $this->jobs->listing($owner, ($pages['jobs_page'] - 1) * 25);
        $events = $this->history->rows($pages['events_page']);
        $makeUrl = fn(array $query) => $this->getUrl('kkpdf/jobs/index', ['_query' => $query]);
        $pager = [];
        foreach (['jobs_page' => $jobs, 'events_page' => $events] as $name => $rows) {
            $page = $pages[$name];
            $pager[$name] = [
                'page' => $page,
                'prev' => $page > 1 ? $makeUrl([$name => $page - 1] + $pages + $filters) : '',
                'next' => count($rows) > 25 ? $makeUrl([$name => $page + 1] + $pages + $filters) : ''
            ];
        }
        $jobs = array_slice($jobs, 0, 25);
        $events = $this->center->decorate(array_slice($events, 0, 25));
        $handoffs = [];
        if ($this->authorization->isAllowed('KramKit_PdfStudio::destinations')) {
            foreach ($this->destinations->listing() as $row) {
                if ($this->access->permits($row['document'], 'pdf')) {
                    $handoffs[] = $row;
                }
            }
        }
        $mailFailures = $this->access->audit() ? $this->history->mailFailures() : 0;
        foreach ($jobs as &$job) {
            $job['allowed'] = $this->access->permits($job['kind'], $job['format']);
            $job['hint'] = Policy::reason((string)$job['reason']);
        }
        unset($job);
        return compact('plan', 'choices', 'stores', 'jobs', 'events', 'filters', 'pager') + [
            'handoffs' => $handoffs, 'audit' => $this->access->audit(), 'mailFailures' => $mailFailures,
            'formKey' => $this->formKey->getFormKey(),
            'refresh' => $makeUrl($pages + $filters),
            'options' => [
                'kind' => Policy::types(), 'format' => History::FORMATS,
                'channel' => History::CHANNELS, 'status' => History::STATES
            ]
        ];
    }
}
