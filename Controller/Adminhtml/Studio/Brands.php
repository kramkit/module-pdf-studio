<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Controller\Adminhtml\Studio;

use KramKit\PdfStudio\Model\Profile\BrandKits;
use KramKit\PdfStudio\Model\Profile\Repository;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Brands extends Action
{
    private const REVIEW = 'kramkit_pdf_brand_review';

    public function __construct(
        Context $context,
        Repository $profiles,
        Schema $schema,
        LoggerInterface $logger,
        private BrandKits $kits,
        private Session $session
    ) {
        parent::__construct($context, $profiles, $schema, $logger);
    }

    protected function process(): array
    {
        if (!$this->_authorization->isAllowed('KramKit_PdfStudio::publish')) {
            throw new LocalizedException(__('You need permission to publish profiles to manage Brand Kits.'));
        }
        return match ($this->field('mode')) {
            'links' => ['links' => $this->kits->links($this->number('source_id')), 'limit' => BrandKits::LIMIT],
            'review' => $this->review(),
            'proof' => $this->kits->proof($this->reviewedPlan(), $this->number('recipient_id')),
            'publish' => $this->publish(),
            default => throw new LocalizedException(__('Choose a Brand Kit action.'))
        };
    }

    private function review(): array
    {
        $this->session->unsetData(self::REVIEW);
        $recipients = $this->field('recipients');
        try {
            $ids = strlen($recipients) <= 512 ? json_decode($recipients, true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $ids = null;
        }
        if (!is_array($ids) || !str_starts_with(ltrim($recipients), '[')) {
            throw new LocalizedException(__('Choose the recipient profiles to review.'));
        }
        $plan = $this->kits->review($this->number('source_id'), $this->number('source_revision'), $ids,
            $this->field('include_background') === '1', $this->field('include_layers') === '1');
        $token = bin2hex(random_bytes(24));
        $this->session->setData(self::REVIEW, ['token' => $token, 'plan' => $plan]);
        return ['token' => $token, 'plan' => $plan];
    }

    private function reviewedPlan(): array
    {
        $review = $this->session->getData(self::REVIEW);
        if (!is_array($review) || !hash_equals($review['token'], $this->field('token'))) {
            throw new LocalizedException(__('Review the selected Brand Kit changes before continuing.'));
        }
        return $review['plan'];
    }

    private function publish(): array
    {
        if ($this->field('confirmed') !== '1') {
            throw new LocalizedException(__('Confirm publication of the reviewed Brand Kit changes.'));
        }
        $plan = $this->reviewedPlan();
        $this->session->unsetData(self::REVIEW);
        return $this->kits->publish($plan, (string)$this->_auth->getUser()->getUserName());
    }
}
