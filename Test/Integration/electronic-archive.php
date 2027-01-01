<?php
declare(strict_types=1);

use KramKit\PdfStudio\Console\Command\ElectronicExport;
use KramKit\PdfStudio\Model\Archive\ElectronicAttachment;
use KramKit\PdfStudio\Model\Archive\ElectronicOriginals;
use KramKit\PdfStudio\Model\Archive\Unavailable;
use KramKit\PdfStudio\Model\Invoice\Cii;
use KramKit\PdfStudio\Model\Invoice\Example;
use KramKit\PdfStudio\Model\Invoice\Service;
use KramKit\PdfStudio\Model\Layout\Renderer;
use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Profile\Schema;
use KramKit\PdfStudio\Model\Settings;
use KramKit\PdfStudio\Plugin\ElectronicOriginal;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Tester\CommandTester;

if (PHP_SAPI !== 'cli' || !is_file(getcwd() . '/app/bootstrap.php')) {
    exit(1);
}
require getcwd() . '/app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
if ($state->getMode() !== State::MODE_DEVELOPER) {
    throw new RuntimeException('Run the electronic archive fixture on a disposable developer installation.');
}
$state->setAreaCode(Area::AREA_ADMINHTML);
$om->configure($om->get(ConfigLoaderInterface::class)->load(Area::AREA_ADMINHTML));
$check = static function (bool $valid, string $name): void {
    if (!$valid) {
        throw new RuntimeException('Failed ' . $name);
    }
    echo 'PASS ' . $name . PHP_EOL;
};
$rejects = static function (callable $call): bool {
    try {
        $call();
    } catch (Unavailable) {
        return true;
    }
    return false;
};
$store = (int)$om->get(StoreManagerInterface::class)->getDefaultStoreView()?->getId();
$config = $om->create(MutableScopeConfigInterface::class);
$config->setValue('kramkit_pdf/delivery/enabled', '1', 'store', $store);
$config->setValue('kramkit_pdf/invoice/admin', 'facturx,facturx_xml,xrechnung', 'store', $store);
$config->setValue('kramkit_pdf/invoice/credits', '1', 'store', $store);
$config->setValue('kramkit_pdf/archive/electronic', '0', 'store', $store);
$plugin = $om->create(ElectronicOriginal::class, ['config' => $config, 'settings' => new Settings($config)]);
$service = $om->get(Service::class);
$archive = $om->get(ElectronicOriginals::class);
$export = static fn(string $format, object $entity, callable $render, ?array $profile = null): string =>
    $plugin->aroundExport($service, $render, $format, $entity, $profile);
$unexpected = static fn() => throw new RuntimeException('Original reuse called the renderer.');

$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection('sales');
$table = static fn(string $name) => $resource->getTableName($name, 'sales');
$insert = static function (string $name, array $fields) use ($db, $table): int {
    $db->insert($table($name), $fields);
    return (int)$db->lastInsertId($table($name));
};
$tag = 'E-ORIGINAL-' . bin2hex(random_bytes(5));
$rows = static function (Invoice $invoice) use ($db, $table, $store): array {
    return $db->fetchAssoc($db->select()->from($table('kramkit_pdf_electronic_original'),
        ['format', 'content', 'bytes', 'issued_at', 'purged_at'])
        ->where('entity_id = ?', $invoice->getId())->where('store_id = ?', $store)->where('document_type = ?', 'invoice'));
};
$xml = static function (object $entity, bool $xrechnung = false, string $type = 'invoice', string $seller = '') use ($om): string {
    $data = Example::data($type);
    $data['number'] = $entity->getIncrementId();
    if ($seller !== '') {
        $data['seller']['name'] = $seller;
    }
    return $om->get(Cii::class)->write($data, $xrechnung) . "\n  ";
};
$pdf = static function (string $attachment) use ($om): string {
    $profile = $om->get(Schema::class)->defaults('invoice');
    return $om->get(Renderer::class)->render([[$profile, $om->get(Sample::class)->data('invoice')]], $attachment);
};
$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Could not create the private test directory.');
}
$path = $directory . '/original.pdf';
$db->beginTransaction();
try {
    $order = $insert('sales_order', ['store_id' => $store, 'increment_id' => $tag, 'state' => 'processing']);
    $invoices = $om->get(InvoiceRepositoryInterface::class);
    $invoice = static fn(string $suffix): Invoice => $invoices->get($insert('sales_invoice', [
        'order_id' => $order, 'store_id' => $store, 'increment_id' => $tag . $suffix, 'state' => Invoice::STATE_PAID
    ]));
    $first = $invoice('-A');
    $second = $invoice('-B');
    $third = $invoice('-C');
    $embedded = $xml($first);
    $hybrid = $pdf($embedded);

    $check($export('facturx', $first, static fn() => $hybrid) === $hybrid && !$rows($first),
        'electronic originals are opt-in per store');
    $config->setValue('kramkit_pdf/archive/electronic', '1', 'store', $store);
    $check($export('facturx', $first, static fn() => $hybrid, $om->get(Schema::class)->defaults('invoice')) === $hybrid
        && !$rows($first), 'explicit Studio previews do not issue an original');
    $check($export('facturx', $first, static fn() => $hybrid) === $hybrid
        && $export('facturx', $first, $unexpected) === $hybrid
        && $archive->export('invoice', (int)$first->getId(), $store, 'facturx') === $hybrid,
        'each issued Factur-X PDF reuses its original bytes without rendering');
    $check($export('facturx_xml', $first, $unexpected) === ElectronicAttachment::xml($hybrid)
        && $archive->export('invoice', (int)$first->getId(), $store, 'facturx_xml') === $embedded,
        'later standalone XML uses exactly the bytes embedded in the first PDF');
    $ciphertext = $rows($first);
    $check((int)$ciphertext['facturx']['bytes'] === strlen($hybrid)
        && $ciphertext['facturx']['content'] !== $hybrid && !str_contains($ciphertext['facturx_xml']['content'], '<rsm:'),
        'the archive retains encrypted material with exact plaintext lengths');

    $config->setValue('kramkit_pdf/invoice/admin', 'facturx_xml,xrechnung', 'store', $store);
    $check($export('facturx', $first, static fn() => 'disabled-by-service') === 'disabled-by-service',
        'existing originals still pass through the current electronic format gate');
    $config->setValue('kramkit_pdf/invoice/admin', 'facturx,facturx_xml,xrechnung', 'store', $store);
    $check($rejects(static fn() => $archive->export('invoice', (int)$first->getId(), $store + 1, 'facturx')),
        'private exports require the original store scope');
    $standalone = $xml($second);
    $check($export('facturx_xml', $second, static fn() => $standalone) === $standalone
        && ElectronicAttachment::xml($export('facturx', $second, static fn() => $pdf($standalone))) === $standalone,
        'an XML-first issue accepts a PDF with the same embedded original');
    $xrechnung = $xml($first, true);
    $check($export('xrechnung', $first, static fn() => $xrechnung) === $xrechnung,
        'XRechnung is preserved as an independent format');

    $credit = $om->get(CreditmemoRepositoryInterface::class)->get($insert('sales_creditmemo', [
        'order_id' => $order, 'invoice_id' => $first->getId(), 'store_id' => $store,
        'increment_id' => $tag . '-CM', 'state' => Creditmemo::STATE_REFUNDED
    ]));
    $creditXml = $xml($credit, false, 'creditmemo');
    $check($export('facturx_xml', $credit, static fn() => $creditXml) === $creditXml
        && $archive->export('creditmemo', (int)$credit->getId(), $store, 'facturx_xml') === $creditXml,
        'saved, refunded credit notes archive by their own entity type and identifier');

    $command = new CommandTester($om->get(ElectronicExport::class));
    $input = ['type' => 'invoice', 'entity-id' => $first->getId(), 'store-id' => $store, 'format' => 'facturx'];
    $check($command->execute($input + ['file' => $path]) === 0 && file_get_contents($path) === $hybrid
        && (fileperms($path) & 0777) === 0600 && $command->execute($input + ['file' => $path]) !== 0,
        'CLI exports exact bytes to a new private file and refuses to overwrite');
    $check($command->execute($input + ['--purge' => true]) !== 0
        && $command->execute($input + ['--purge' => true, '--confirm' => true]) === 0
        && $rows($first)['facturx']['content'] === null && $rows($first)['facturx_xml']['content'] === null
        && $archive->export('invoice', (int)$first->getId(), $store, 'xrechnung') === $xrechnung,
        'confirmed Factur-X purge removes both related formats and preserves XRechnung');
    $check($rejects(static fn() => $export('facturx_xml', $first, $unexpected)), 'purged originals cannot be reissued');

    $issuedXml = $xml($third);
    $alternate = $pdf($xml($third, false, 'invoice', 'Replacement seller'));
    $export('facturx_xml', $third, static fn() => $issuedXml);
    $check($rejects(static fn() => $export('facturx', $third, static fn() => $alternate))
        && !isset($rows($third)['facturx']) && $archive->export('invoice', (int)$third->getId(), $store, 'facturx_xml') === $issuedXml,
        'a different embedded XML fails closed while the existing XML remains readable');
} finally {
    $db->rollBack();
    if (is_file($path)) {
        unlink($path);
    }
    rmdir($directory);
}
