<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Data\Media;
use KramKit\PdfStudio\Model\Layout\Markup;
use KramKit\PdfStudio\Model\Layout\Sample;
use KramKit\PdfStudio\Model\Layout\Tokens;
use KramKit\PdfStudio\Model\Profile\Matcher;
use KramKit\PdfStudio\Model\Profile\Schema;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

spl_autoload_register(static function (string $class): void {
    $prefix = 'KramKit\\PdfStudio\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__, 2) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});
require_once dirname((new \ReflectionClass(\Magento\Framework\Phrase::class))->getFileName()) . '/Phrase/__.php';

final class StudioTest extends TestCase
{
    public function testMatchingRanksPriorityThenSpecificityThenLowestId(): void
    {
        $schema = new Schema();
        $base = $schema->defaults('invoice');
        $context = ['type' => 'invoice', 'store_id' => 2, 'group_id' => 4, 'country' => 'US'];
        $profiles = [
            8 => array_replace($base, ['store_id' => 2, 'priority' => 10, 'name' => 'higher id']),
            3 => array_replace($base, ['store_id' => 2, 'priority' => 10, 'name' => 'lower id']),
            1 => array_replace($base, ['priority' => 10, 'name' => 'generic']),
            2 => array_replace($base, ['store_id' => 5, 'priority' => 99, 'name' => 'wrong store']),
        ];
        $matcher = new Matcher();
        self::assertSame('lower id', $matcher->select($profiles, $context)['name']);
        $profiles[1]['priority'] = 11;
        self::assertSame('generic', $matcher->select($profiles, $context)['name']);
        self::assertNull($matcher->select($profiles, ['type' => 'order']));
    }

    public function testDraftRejectsUnsupportedFieldsAndPriceFreeProfilesRemoveMoney(): void
    {
        $schema = new Schema();
        foreach (Schema::NO_PRICE as $type) {
            $profile = $schema->defaults($type);
            if ($type !== 'terms') {
                $profile['columns'] = ['name', 'price', 'total'];
            }
            $profile['show_totals'] = true;
            $profile['show_payment'] = true;
            $result = $schema->validate($profile);
            self::assertSame([], array_values(array_intersect($result['columns'], Schema::MONEY)));
            self::assertFalse($result['show_totals']);
            self::assertFalse($result['show_payment']);
        }
        $this->expectException(LocalizedException::class);
        $schema->validate(['type' => 'order', 'unexpected' => 'value']);
    }

    public function testInvalidDraftJsonIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        (new Schema())->decode('{invalid');
    }

    public function testTokensAndMarkupEscapeMerchantAndCustomerValues(): void
    {
        $tokens = new Tokens();
        self::assertSame('invoice-42.pdf', $tokens->filename('{{type}}-{{number}}', ['type' => 'invoice', 'number' => '42']));
        self::assertSame('evil.pdf', $tokens->filename('../evil', []));
        $profile = (new Schema())->defaults('invoice');
        $profile['brand'] = '<script>alert(1)</script>';
        $profile['title'] = '{{customer_name}}';
        $profile['footer'] = '<b>footer</b>';
        $data = (new Sample())->data('invoice');
        $data['customer_name'] = '<img src=x onerror=alert(1)>';
        $data['items'][0]['name'] = '<svg onload=alert(1)>';
        $markup = new Markup($tokens);
        $html = $markup->body($profile, $data);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<svg', $html);
        self::assertStringContainsString('&lt;svg', $html);
        self::assertStringContainsString('&lt;img', $html);
        self::assertStringContainsString('&lt;b&gt;footer&lt;/b&gt;', $markup->footer($profile, $data));
    }

    public function testMediaResamplesAndRejectsTraversalAndSymlinks(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('GD is required.');
        }
        $root = sys_get_temp_dir() . '/pdfstudio-' . bin2hex(random_bytes(8));
        mkdir($root . '/catalog/product', 0700, true);
        $image = imagecreatetruecolor(600, 300);
        imagepng($image, $root . '/catalog/product/example.png');
        imagepng($image, $root . '/outside.png');
        unset($image);
        symlink($root . '/outside.png', $root . '/catalog/product/link.png');
        try {
            $directories = $this->createMock(DirectoryList::class);
            $directories->method('getPath')->with(DirectoryList::MEDIA)->willReturn($root);
            $media = new Media($directories);
            $result = $media->load('example.png');
            self::assertStringStartsWith('data:image/png;base64,', $result);
            $decoded = base64_decode(substr($result, strlen('data:image/png;base64,')), true);
            self::assertSame([240, 120], array_slice(getimagesizefromstring($decoded), 0, 2));
            $large = $media->load('example.png', false, true);
            $largeBytes = base64_decode(substr($large, strlen('data:image/png;base64,')), true);
            self::assertSame([580, 290], array_slice(getimagesizefromstring($largeBytes), 0, 2));
            self::assertSame('', $media->load('../../outside.png'));
            self::assertSame('', $media->load('link.png'));
            self::assertSame('', $media->load("example.png\0"));
        } finally {
            unlink($root . '/catalog/product/link.png');
            unlink($root . '/catalog/product/example.png');
            unlink($root . '/outside.png');
            rmdir($root . '/catalog/product');
            rmdir($root . '/catalog');
            rmdir($root);
        }
    }
}
