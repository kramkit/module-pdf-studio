<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Invoice;

use KramKit\PdfStudio\Model\Data\Media;
use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Profile\Repository;
use KramKit\PdfStudio\Model\Profile\Schema;
use KramKit\PdfStudio\Model\Settings;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Store\Model\App\EmulationFactory;
use Magento\Store\Model\ScopeInterface;

class Service
{
    public const FORMATS = ['facturx' => 'Factur-X PDF', 'facturx_xml' => 'Factur-X XML', 'xrechnung' => 'XRechnung XML'];

    public function __construct(
        private Settings $settings,
        private Mapper $mapper,
        private Cii $cii,
        private Documents $documents,
        private Repository $profiles,
        private Renderer $renderer,
        private Schema $schema,
        private Media $media,
        private ScopeConfigInterface $config,
        private EmulationFactory $emulation
    ) {
    }

    public function mime(string $format): string
    {
        if (!isset(self::FORMATS[$format])) {
            throw new LocalizedException(__('Choose a supported electronic document format.'));
        }
        return $format === 'facturx' ? 'application/pdf' : 'application/xml';
    }

    public function filename(string $format, object $invoice): string
    {
        $suffix = $this->mime($format) === 'application/pdf' ? '.pdf' : '.xml';
        $id = preg_replace('/[^a-zA-Z0-9_-]+/', '-', (string)$invoice->getIncrementId());
        $prefix = str_replace('_xml', '', $format) . ($invoice instanceof Creditmemo ? '-credit-note-' : '-');
        return $prefix . substr($id, 0, 100) . $suffix;
    }

    public function example(string $format, ?array $profile = null, string $type = 'invoice'): string
    {
        $profile ??= $this->schema->defaults($type);
        $type = $profile['type'];
        $profile['title'] = $type === 'creditmemo' ? (string)__('Sample credit note') : (string)__('Sample invoice');
        return $this->generate($format, Example::data($type), $profile, '');
    }

    public function export(string $format, object $invoice, ?array $profile = null): string
    {
        return $this->renderDocument($format, $invoice, $profile);
    }

    /** Validate the current rendering without issuing, delivering or exposing a file. */
    public function checkSize(string $format, object $invoice): int
    {
        return strlen($this->renderDocument($format, $invoice, null));
    }

    private function renderDocument(string $format, object $invoice, ?array $profile): string
    {
        return $this->withDocument($invoice, [$format], function ($data, $storeId) use ($invoice, $format, $profile) {
            $profile ??= $this->profiles->resolve($this->documents->context($data['type'] ?? 'invoice', $invoice));
            $logo = '';
            if ($format === 'facturx' && $profile['show_logo']) {
                $path = $this->config->getValue('sales/identity/logo', ScopeInterface::SCOPE_STORE, $storeId);
                $logo = $this->media->load((string)$path, true);
            }
            return $this->generate($format, $data, $profile, $logo);
        });
    }

    /** Return a local preflight summary without addresses, payment identifiers or XML. */
    public function inspect(?object $invoice, string $type = 'invoice'): array
    {
        if (!$invoice) {
            return Preflight::report(Example::data($type), array_keys(self::FORMATS));
        }
        return $this->withDocument($invoice, array_keys(self::FORMATS),
            static fn($data, $storeId, $enabled) => Preflight::report($data, $enabled));
    }

    private function withDocument(object $invoice, array $formats, callable $action): mixed
    {
        $storeId = (int)$invoice->getStoreId();
        $type = $invoice instanceof Creditmemo ? 'creditmemo' : 'invoice';
        $enabled = array_filter($formats, fn($format) => $this->settings->invoice('admin', $format, $storeId, $type));
        if (!$enabled || (int)$invoice->getOrder()->getStoreId() !== $storeId) {
            throw new LocalizedException(__('Enable this electronic document format in the document store view first.'));
        }
        $scope = $this->emulation->create();
        try {
            $scope->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
            $data = $this->prepare($invoice, $this->settings->invoiceOptions($storeId));
            return $action($data, $storeId, $enabled);
        } finally {
            $scope->stopEnvironmentEmulation();
        }
    }

    private function prepare(object $invoice, array $options): array
    {
        $options['due_days'] = filter_var($options['due_days'], FILTER_VALIDATE_INT);
        if (!in_array($options['reference_field'], ['', 'buyer_reference', 'customer_reference', 'leitweg_id', 'po_number'], true)) {
            throw new LocalizedException(__('Select an allowed order reference field.'));
        }
        $data = $this->mapper->map($invoice, $options);
        if (($options['evidence'] ?? '') === '1') {
            $credit = $invoice instanceof Creditmemo;
            $data = Evidence::apply($data, $credit ? $invoice->getInvoice() : $invoice, $credit);
        }
        $data['has_discount'] = (float)$invoice->getDiscountAmount() != 0;
        $data['seller'] = array_intersect_key($options, array_flip([
            'name', 'street', 'city', 'postcode', 'country', 'vat_id', 'contact', 'phone'
        ]));
        $data['seller']['email'] = $options['email_address'];
        $data['seller']['vat_id'] = strtoupper(str_replace(' ', '', $options['vat_id']));
        $data['service_date'] = '';
        if ($options['date_field'] !== '') {
            if (!preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $options['date_field'])) {
                throw new LocalizedException(__('Check the invoice field for the actual delivery or service date.'));
            }
            $issued = $invoice instanceof Creditmemo ? $invoice->getInvoice() : $invoice;
            $value = (string)$issued->getData($options['date_field']);
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$date || $date->format('Y-m-d') !== $value || (int)$date->format('Y') < 1) {
                throw new LocalizedException(__('Enter an actual delivery or service date in YYYY-MM-DD format on the invoice.'));
            }
            $data['service_date'] = $value;
        }
        if ($invoice instanceof Creditmemo) {
            $data['payment_code'] = '1';
            $data['iban'] = '';
            return $data;
        }
        $data['iban'] = strtoupper(str_replace(' ', '', $options['iban']));
        $methods = [];
        foreach (preg_split('/[\r\n,]+/', $options['methods'], -1, PREG_SPLIT_NO_EMPTY) as $mapping) {
            if (!preg_match('/\A([a-zA-Z0-9_-]+)\s*=\s*(\d{2})\z/', trim($mapping), $pair)
                || isset($methods[$pair[1]]) || !isset(Rules::METHODS[$pair[2]])) {
                throw new LocalizedException(__('Check the payment mapping. Use one unique method=code per line.'));
            }
            $methods[$pair[1]] = $pair[2];
        }
        $data['payment_code'] = $methods[(string)$invoice->getOrder()->getPayment()?->getMethod()] ?? '';
        if ($data['payment_code'] === '48') {
            $data['card_last4'] = (string)$invoice->getOrder()->getPayment()?->getCcLast4();
        }
        return $data;
    }

    private function generate(string $format, array $data, array $profile, string $logo): string
    {
        $this->mime($format);
        if ($profile['type'] !== ($data['type'] ?? 'invoice')) {
            throw new LocalizedException(__('Choose a profile for this electronic document type.'));
        }
        $xml = $this->cii->write($data, $format === 'xrechnung');
        if ($format !== 'facturx') {
            return $xml;
        }
        [$profile, $view] = Presentation::sheet($this->schema->validate($profile), $data, $logo);
        return $this->renderer->render([[$profile, $view]], $xml);
    }
}
