<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Queue;

use KramKit\PdfStudio\Model\Invoice\Service;
use KramKit\PdfStudio\Model\Source;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\Acl\Builder;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\User\Model\UserFactory;

class Access
{
    public function __construct(
        private Session $session,
        private AuthorizationInterface $authorization,
        private Source $source,
        private UserFactory $users,
        private Builder $builder
    ) {
    }

    public function owner(): int
    {
        $owner = (int)$this->session->getUser()?->getId();
        if (!$owner || !$this->authorization->isAllowed('KramKit_PdfStudio::jobs')) {
            throw new AuthorizationException(__('You cannot access print jobs.'));
        }
        return $owner;
    }

    public function audit(): bool
    {
        return $this->authorization->isAllowed('KramKit_PdfStudio::history');
    }

    public function permits(string $type, string $format): bool
    {
        foreach ($this->resources($type, $format) as $resource) {
            if (!$this->authorization->isAllowed($resource)) {
                return false;
            }
        }
        return true;
    }

    /** Cron has no backend session. Resolve the owner's current role from Magento. */
    public function worker(int $owner, string $type, string $format): bool
    {
        $user = $this->users->create()->load($owner);
        if (!$user->getId() || !(int)$user->getIsActive() || !($role = $user->getRole()->getId())) {
            return false;
        }
        $this->builder->resetRuntimeAcl();
        $acl = $this->builder->getAcl();
        foreach ($this->resources($type, $format) as $resource) {
            if (!$acl->hasResource($resource) || !$acl->isAllowed($role, $resource)) {
                return false;
            }
        }
        return true;
    }

    private function resources(string $type, string $format): array
    {
        $required = ['KramKit_PdfStudio::jobs', 'KramKit_PdfStudio::print', $this->source->acl(Policy::origin($type))];
        if ($type === 'packet') {
            $required = array_unique([...$required, ...\KramKit\PdfStudio\Model\OrderSet::resources($type)]);
        }
        if (isset(Service::FORMATS[$format])) {
            $required[] = 'KramKit_PdfStudio::invoice';
        }
        return $required;
    }
}
