<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Console\Command;

use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Profile\Repository;
use KramKit\PdfStudio\Model\Profile\Schema;
use KramKit\PdfStudio\Model\Readiness;
use KramKit\PdfStudio\Model\Settings;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Check extends Command
{
    public function __construct(
        private State $state,
        private Schema $schema,
        private Documents $documents,
        private Repository $repository,
        private StoreManagerInterface $stores,
        private Settings $settings,
        private Readiness $readiness
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:pdf:check')
            ->setDescription('Render and parse sample documents without saving or sending them')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view code')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Limit to one document type')
            ->addOption('readiness', null, InputOption::VALUE_NONE, 'Also inspect PDF storage, encryption and worker activity')
            ->addOption('require-cron', null, InputOption::VALUE_NONE, 'Include readiness and fail without a successful print cron in 15 minutes')
            ->addOption('published', null, InputOption::VALUE_NONE, 'Also check published profiles for the selected store');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->state->emulateAreaCode(Area::AREA_FRONTEND, function () use ($input, $output) {
            $store = $input->getOption('store') !== null
                ? $this->stores->getStore($input->getOption('store')) : $this->stores->getDefaultStoreView();
            $id = (int)$store->getId();
            if (!$id) {
                throw new \InvalidArgumentException('Choose a storefront store view.');
            }
            $output->writeln(sprintf(
                'Store %s, delivery %s', $store->getCode(), $this->settings->enabled($id) ? 'enabled' : 'disabled'
            ));
            $strict = (bool)$input->getOption('require-cron');
            if ($strict || $input->getOption('readiness')) {
                $blocked = false;
                foreach ($this->readiness->inspect($strict) as [$level, $message]) {
                    $output->writeln($level . ' ' . $message);
                    $blocked = $blocked || $level === 'FAIL';
                }
                if ($blocked) {
                    return self::FAILURE;
                }
            }
            $type = $input->getOption('type');
            $jobs = [];
            foreach ($type !== null ? [$type] : array_keys(Schema::TYPES) as $key) {
                $jobs[$key] = $this->schema->defaults($key);
            }
            if ($input->getOption('published')) {
                foreach ($this->repository->all() as $profile) {
                    if (!$profile['published']) {
                        continue;
                    }
                    $active = $this->repository->revision($profile['id'], $profile['published']);
                    if (($type === null || $active['type'] === $type) && in_array($active['store_id'], [0, $id], true)) {
                        $jobs['Profile ' . $profile['id'] . ' revision ' . $profile['published']] = $active;
                    }
                }
            }
            $failed = 0;
            foreach ($jobs as $name => $profile) {
                $profile['store_id'] = $id;
                try {
                    $bytes = $this->documents->preview($profile, null);
                    $pages = count(\Zend_Pdf::parse($bytes)->pages);
                    if (!$pages) {
                        throw new \RuntimeException('Empty document.');
                    }
                    $output->writeln(sprintf('<info>PASS</info> %s (%d pages, %d bytes)', $name, $pages, strlen($bytes)));
                } catch (\Throwable $e) {
                    $output->writeln('<error>FAIL</error> ' . $name . ' ' . $e->getMessage());
                    ++$failed;
                }
            }
            return $failed ? self::FAILURE : self::SUCCESS;
        });
    }
}
