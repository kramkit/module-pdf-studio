<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Console\Command;

use KramKit\PdfStudio\Model\Data\CatalogPricing;
use KramKit\PdfStudio\Model\Data\CatalogVolumes;
use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Layout\Brochure;
use KramKit\PdfStudio\Model\Layout\CatalogOutput;
use KramKit\PdfStudio\Model\Layout\ColumnStyle;
use KramKit\PdfStudio\Model\Profile\Repository;
use KramKit\PdfStudio\Model\Settings;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class CatalogGenerate extends Command
{
    public function __construct(
        private State $state,
        private StoreManagerInterface $stores,
        private Settings $settings,
        private Repository $profiles,
        private CatalogVolumes $selection,
        private CatalogOutput $files,
        private Documents $documents,
        private GroupRepositoryInterface $groups,
        private IndexerRegistry $indexers,
        private Manager $modules
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:pdf:catalog:generate')
            ->setDescription('Generate private catalog PDF volumes for a storefront store view')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view code')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'New directory name under var/kramkit-pdf/catalog')
            ->addOption('category', null, InputOption::VALUE_REQUIRED, 'Limit to products assigned to this active category ID')
            ->addOption('attribute', null, InputOption::VALUE_REQUIRED, 'Storefront-approved product attribute code')
            ->addOption('value', null, InputOption::VALUE_REQUIRED, 'Exact store attribute value or numeric option ID')
            ->addOption('volume-size', null, InputOption::VALUE_REQUIRED, 'Products per independent volume, from 1 to 50', '24')
            ->addOption('customer-group', null, InputOption::VALUE_REQUIRED, 'Explicit Magento customer group ID for private simple product pricing')
            ->addOption('quantity', null, InputOption::VALUE_REQUIRED, 'Whole units used to select the quantity price');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $storeCode = (string)$input->getOption('store');
        $name = (string)$input->getOption('output');
        $category = self::number($input, 'category', 1, PHP_INT_MAX);
        $size = self::number($input, 'volume-size', 1, 50);
        $group = self::number($input, 'customer-group', 0, PHP_INT_MAX);
        $quantity = self::number($input, 'quantity', 1, 1000000);
        $attribute = $input->getOption('attribute');
        $value = $input->getOption('value');
        if ($storeCode === '' || $name === '' || $category === false || $size === false || $group === false
            || $quantity === false || (($group === null) !== ($quantity === null)) || (($attribute === null) !== ($value === null))) {
            $output->writeln('Supply the store code and a new output name. Use attribute with value and customer group with quantity. Check numeric option ranges.');
            return self::INVALID;
        }

        try {
            $result = $this->state->emulateAreaCode(Area::AREA_FRONTEND, function () use (
                $storeCode, $name, $category, $size, $group, $quantity, $attribute, $value
            ): array {
                $store = $this->stores->getStore($storeCode);
                if (!$store instanceof Store || !(int)$store->getId() || !$store->getIsActive()
                    || !$this->settings->enabled((int)$store->getId())) {
                    throw new LocalizedException(__('Enable PDF Studio for an active storefront store view first.'));
                }
                $profile = $this->profiles->resolve(['type' => 'catalog', 'store_id' => (int)$store->getId()]);
                if (!Brochure::active($profile)) {
                    throw new LocalizedException(__('Publish a catalog brochure profile for the selected store first.'));
                }
                $pricing = $group === null ? null : $this->pricing($store, $group, $quantity);
                if ($pricing !== null && !in_array('price', $profile['columns'], true)) {
                    $profile['columns'][] = 'price';
                    ColumnStyle::automatic($profile);
                }
                $volumes = $this->selection->select($store, $profile, $size, $category, $attribute, $value, $pricing);
                return $this->files->write($name, $this->render($volumes, $profile, $pricing));
            });
        } catch (LocalizedException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }
        [$directory, $volumes, $products] = $result;
        $output->writeln(sprintf('Exported %d products in %d PDF volumes to %s.', $products, $volumes, $directory), OutputInterface::OUTPUT_RAW);
        return self::SUCCESS;
    }

    private function pricing(Store $store, int $group, int $quantity): CatalogPricing
    {
        foreach (['Magento_CatalogPermissions', 'Magento_SharedCatalog', 'KramKit_CatalogPermissions'] as $module) {
            if ($this->modules->isEnabled($module)) {
                throw new LocalizedException(__('Private group pricing is unavailable with catalog permission or shared catalog modules.'));
            }
        }
        $customerGroup = $this->groups->getById($group);
        $excluded = $customerGroup->getExtensionAttributes()?->getExcludeWebsiteIds() ?? [];
        if (in_array((int)$store->getWebsiteId(), array_map('intval', $excluded), true)) {
            throw new LocalizedException(__('Choose a customer group available on the selected store website.'));
        }
        if (!$this->indexers->get('catalog_product_price')->isValid()) {
            throw new LocalizedException(__('Refresh the Magento product price index before exporting group prices.'));
        }
        return new CatalogPricing($group, $quantity);
    }

    private function render(iterable $volumes, array $profile, ?CatalogPricing $pricing): \Generator
    {
        foreach ($volumes as $products) {
            yield [$this->documents->catalogVolume($products, $profile, $pricing), count($products)];
        }
    }

    private static function number(InputInterface $input, string $key, int $minimum, int $maximum): int|false|null
    {
        $value = $input->getOption($key);
        return $value === null ? null : filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $minimum, 'max_range' => $maximum]
        ]);
    }
}
