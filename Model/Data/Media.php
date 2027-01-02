<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Data;

use Magento\Framework\App\Filesystem\DirectoryList;

class Media
{
    private const MAX_BYTES = 5_242_880;
    private const MAX_PIXELS = 16_000_000;

    public function __construct(private DirectoryList $directories)
    {
    }

    /** Decode and resample a local raster before handing it to the PDF library. */
    public function load(string $relative, bool $logo = false, bool $brochure = false): string
    {
        if ($relative === '' || $relative === 'no_selection' || str_contains($relative, "\0")) {
            return '';
        }
        $folder = $logo ? '/sales/store/logo' : '/catalog/product';
        $base = realpath($this->directories->getPath(DirectoryList::MEDIA) . $folder);
        $path = $base ? realpath($base . '/' . ltrim($relative, '/')) : false;
        if (!$path || !str_starts_with($path, $base . DIRECTORY_SEPARATOR)
            || !is_file($path) || !is_readable($path) || filesize($path) > self::MAX_BYTES) {
            return '';
        }
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return '';
        }
        $size = @getimagesizefromstring($bytes);
        if (!$size || !in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)
            || min($size[0], $size[1]) < 1 || $size[0] * $size[1] > self::MAX_PIXELS) {
            return '';
        }
        $source = @imagecreatefromstring($bytes);
        if (!$source) {
            return '';
        }
        $ratio = min(1, ($logo ? 480 : ($brochure ? 580 : 240)) / max($size[0], $size[1]));
        $width = max(1, (int)round($size[0] * $ratio));
        $height = max(1, (int)round($size[1] * $ratio));
        $thumbnail = imagecreatetruecolor($width, $height);
        imagealphablending($thumbnail, false);
        imagesavealpha($thumbnail, true);
        imagecopyresampled($thumbnail, $source, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
        ob_start();
        try {
            imagepng($thumbnail);
            return 'data:image/png;base64,' . base64_encode((string)ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }
}
