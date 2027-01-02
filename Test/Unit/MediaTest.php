<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Test\Unit;

use KramKit\PdfStudio\Model\Data\Media;
use Magento\Framework\App\Filesystem\DirectoryList;
use PHPUnit\Framework\TestCase;

final class MediaTest extends TestCase
{
    public function testCatalogMediaResamplesSupportedImagesWithinTheByteLimit(): void
    {
        $root = sys_get_temp_dir() . '/pdf-studio-media-' . bin2hex(random_bytes(8));
        $directory = $root . '/catalog/product';
        mkdir($directory, 0700, true);
        $path = $directory . '/sample.png';
        try {
            imagepng(imagecreatetruecolor(480, 240), $path);
            $directories = $this->createStub(DirectoryList::class);
            $directories->method('getPath')->willReturn($root);
            $media = new Media($directories);
            $data = $media->load('sample.png');
            $prefix = 'data:image/png;base64,';
            self::assertStringStartsWith($prefix, $data);
            [$width, $height] = getimagesizefromstring(base64_decode(substr($data, strlen($prefix)), true));
            self::assertSame([240, 120], [$width, $height]);

            $handle = fopen($path, 'r+b');
            try {
                ftruncate($handle, 5_242_881);
            } finally {
                fclose($handle);
            }
            clearstatcache(true, $path);
            self::assertSame('', $media->load('sample.png'));
        } finally {
            unlink($path);
            rmdir($directory);
            rmdir(dirname($directory));
            rmdir($root);
        }
    }
}
