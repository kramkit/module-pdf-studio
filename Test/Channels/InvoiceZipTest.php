<?php
declare(strict_types=1);

use KramKit\PdfStudio\Controller\Adminhtml\Printout\Mass;
use KramKit\PdfStudio\Model\Invoice\Service;
use KramKit\PdfStudio\Model\Settings;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\DataObject;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Model\ResourceModel\Order\Invoice\Collection;
use Magento\Sales\Model\ResourceModel\Order\Invoice\CollectionFactory;
use Magento\Ui\Component\MassAction\Filter;
use PHPUnit\Framework\TestCase;

require_once dirname((new ReflectionClass(\Magento\Framework\Phrase::class))->getFileName()) . '/Phrase/__.php';

final class InvoiceZipTest extends TestCase
{
    public function testEachInvoiceIsAnIndividualArchiveEntry(): void
    {
        $entities = [new DataObject(['store_id' => 1, 'increment_id' => 'one']),
            new DataObject(['store_id' => 2, 'increment_id' => 'two'])];
        $export = $this->createMock(Service::class);
        $export->expects(self::exactly(2))->method('export')->willReturnCallback(
            fn($format, $entity) => '<invoice>' . $entity->getIncrementId() . '</invoice>'
        );
        $export->method('filename')->willReturn('../invoice.xml');
        $settings = $this->createStub(Settings::class);
        $settings->method('invoice')->willReturn(true);
        $raw = new Raw();
        $factory = $this->createStub(ResultFactory::class);
        $factory->method('create')->willReturn($raw);
        $controller = $this->controller($entities, $settings, $export, $factory);
        self::assertSame($raw, $controller->execute());
        $bytes = (new ReflectionProperty(Raw::class, 'contents'))->getValue($raw);
        $path = tempnam(sys_get_temp_dir(), 'zip');
        try {
            file_put_contents($path, $bytes);
            $zip = new ZipArchive();
            self::assertTrue($zip->open($path));
            self::assertSame(2, $zip->numFiles);
            self::assertSame('1-.._invoice.xml', $zip->getNameIndex(0));
            self::assertSame('2-.._invoice.xml', $zip->getNameIndex(1));
            self::assertSame('<invoice>one</invoice>', $zip->getFromIndex(0));
            self::assertSame('<invoice>two</invoice>', $zip->getFromIndex(1));
            $zip->close();
        } finally {
            unlink($path);
        }
    }

    public function testMixedStoresAreRejectedBeforeAnyExport(): void
    {
        $entities = [new DataObject(['store_id' => 1]), new DataObject(['store_id' => 2])];
        $settings = $this->createStub(Settings::class);
        $settings->method('invoice')->willReturnCallback(fn($channel, $format, $store) => $store === 1);
        $export = $this->createMock(Service::class);
        $export->expects(self::never())->method('export');
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addErrorMessage');
        $redirect = $this->createStub(\Magento\Backend\Model\View\Result\Redirect::class);
        $redirect->method('setRefererUrl')->willReturnSelf();
        $redirectFactory = $this->createStub(\Magento\Backend\Model\View\Result\RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);
        $controller = $this->controller($entities, $settings, $export, $this->createStub(ResultFactory::class));
        $this->set($controller, 'messageManager', $messages);
        $this->set($controller, 'resultRedirectFactory', $redirectFactory);
        self::assertSame($redirect, $controller->execute());
    }

    public function testCreditMemoMassActionCreatesXmlArchive(): void
    {
        $entities = [new DataObject(['store_id' => 1]), new DataObject(['store_id' => 2])];
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::exactly(2))->method('invoice')->willReturnCallback(
            function ($channel, $format, $store, $type) {
                self::assertSame('admin', $channel);
                self::assertSame('xrechnung', $format);
                self::assertContains($store, [1, 2]);
                self::assertSame('creditmemo', $type);
                return true;
            }
        );
        $export = $this->createMock(Service::class);
        $export->expects(self::exactly(2))->method('export')->willReturn('<credit/>');
        $export->method('filename')->willReturn('creditmemo.xml');
        $raw = new Raw();
        $factory = $this->createStub(ResultFactory::class);
        $factory->method('create')->willReturn($raw);
        $controller = $this->controller($entities, $settings, $export, $factory, 'creditmemo');
        self::assertSame($raw, $controller->execute());
        $path = tempnam(sys_get_temp_dir(), 'zip');
        try {
            file_put_contents($path, (new ReflectionProperty(Raw::class, 'contents'))->getValue($raw));
            $zip = new ZipArchive();
            self::assertTrue($zip->open($path));
            self::assertSame(2, $zip->numFiles);
            self::assertSame('<credit/>', $zip->getFromName('1-creditmemo.xml'));
            self::assertSame('<credit/>', $zip->getFromName('2-creditmemo.xml'));
            $zip->close();
        } finally {
            unlink($path);
        }
    }

    public function testCreditMemoMassActionRequiresBothSalesAndElectronicPermissions(): void
    {
        foreach (['Magento_Sales::sales_creditmemo', 'KramKit_PdfStudio::invoice'] as $denied) {
            $forward = $this->createMock(\Magento\Framework\Controller\Result\Forward::class);
            $forward->expects(self::once())->method('forward')->with('denied')->willReturnSelf();
            $results = $this->createStub(ResultFactory::class);
            $results->method('create')->willReturn($forward);
            $export = $this->createMock(Service::class);
            $export->expects(self::never())->method('export');
            $controller = $this->controller([], $this->createStub(Settings::class), $export, $results, 'creditmemo');
            $auth = $this->createStub(AuthorizationInterface::class);
            $auth->method('isAllowed')->willReturnCallback(fn($resource) => $resource !== $denied);
            $this->set($controller, '_authorization', $auth);
            self::assertSame($forward, $controller->execute());
        }
    }

    public function testCreditMemoMassActionRejectsDisabledStoreBeforeExport(): void
    {
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::exactly(2))->method('invoice')->willReturnCallback(
            fn($channel, $format, $store, $type) => $type === 'creditmemo' && $store === 1
        );
        $export = $this->createMock(Service::class);
        $export->expects(self::never())->method('export');
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addErrorMessage');
        $redirect = $this->createStub(\Magento\Backend\Model\View\Result\Redirect::class);
        $redirect->method('setRefererUrl')->willReturnSelf();
        $redirectFactory = $this->createStub(\Magento\Backend\Model\View\Result\RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);
        $controller = $this->controller([new DataObject(['store_id' => 1]), new DataObject(['store_id' => 2])],
            $settings, $export, $this->createStub(ResultFactory::class), 'creditmemo');
        $this->set($controller, 'messageManager', $messages);
        $this->set($controller, 'resultRedirectFactory', $redirectFactory);
        self::assertSame($redirect, $controller->execute());
    }

    private function controller(array $entities, Settings $settings, Service $export, ResultFactory $results, string $type = 'invoice'): Mass
    {
        $controller = (new ReflectionClass(Mass::class))->newInstanceWithoutConstructor();
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnMap([['type', null, $type], ['format', '', 'xrechnung']]);
        $auth = $this->createStub(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturn(true);
        $collection = $this->createStub($type === 'creditmemo'
            ? \Magento\Sales\Model\ResourceModel\Order\Creditmemo\Collection::class : Collection::class);
        $collection->method('getSize')->willReturn(count($entities));
        $collection->method('getItems')->willReturn($entities);
        $invoices = $this->createStub($type === 'creditmemo'
            ? \Magento\Sales\Model\ResourceModel\Order\Creditmemo\CollectionFactory::class : CollectionFactory::class);
        $invoices->method('create')->willReturn($collection);
        $filter = $this->createStub(Filter::class);
        $filter->method('getCollection')->willReturn($collection);
        foreach (['_request' => $request, '_authorization' => $auth, ($type === 'creditmemo' ? 'creditmemos' : 'invoices') => $invoices,
            'filter' => $filter, 'settings' => $settings, 'invoiceExport' => $export, 'resultFactory' => $results] as $key => $value) {
            $this->set($controller, $key, $value);
        }
        return $controller;
    }

    private function set(Mass $controller, string $property, object $value): void
    {
        (new ReflectionProperty(Mass::class, $property))->setValue($controller, $value);
    }
}
