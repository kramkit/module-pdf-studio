<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Layout;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;

/** Store an operator export in a new private directory under Magento var. */
class CatalogOutput
{
    public function __construct(private DirectoryList $directories)
    {
    }

    public function write(string $name, iterable $volumes): array
    {
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', $name)) {
            throw new LocalizedException(__('Use a new output name of up to 64 letters, digits, hyphens or underscores.'));
        }
        $var = realpath($this->directories->getPath(DirectoryList::VAR_DIR));
        $pub = realpath($this->directories->getPath(DirectoryList::PUB));
        if ($var === false || ($pub !== false && ($var === $pub || str_starts_with($var, $pub . DIRECTORY_SEPARATOR)))) {
            throw new LocalizedException(__('A private Magento var directory is required to export catalog PDFs.'));
        }
        $root = $this->privateDirectory($this->privateDirectory($var . '/kramkit-pdf') . '/catalog');
        $directory = $root . '/' . $name;
        if (!@mkdir($directory, 0700)) {
            throw new LocalizedException(__('Could not create the catalog export directory. Choose a new output name.'));
        }

        $paths = [];
        $products = 0;
        $complete = false;
        $previousMask = umask(0077);
        try {
            foreach ($volumes as [$bytes, $count]) {
                $path = $directory . '/volume-' . sprintf('%04d', count($paths) + 1) . '.pdf';
                $this->writeVolume($path, $bytes, $paths);
                $products += $count;
            }
            if (!$paths) {
                throw new LocalizedException(__('No enabled, catalog-visible products matched the store and filters.'));
            }
            $complete = true;
            return [$directory, count($paths), $products];
        } finally {
            umask($previousMask);
            if (!$complete) {
                foreach ($paths as $path) {
                    @unlink($path);
                }
                if (!@rmdir($directory)) {
                    throw new LocalizedException(__('Could not remove the incomplete catalog export directory at %1.', $directory));
                }
            }
        }
    }

    private function privateDirectory(string $path): string
    {
        if (!is_dir($path)) {
            @mkdir($path, 0700);
        }
        $permissions = @fileperms($path);
        if (is_link($path) || !is_dir($path) || $permissions === false || ($permissions & 0022) !== 0) {
            throw new LocalizedException(__('The catalog export parent directories must be real directories writable only by their owner.'));
        }
        return $path;
    }

    private function writeVolume(string $path, string $bytes, array &$paths): void
    {
        $file = @fopen($path, 'xb');
        if (!$file) {
            throw new LocalizedException(__('Could not create a catalog volume file.'));
        }
        $paths[] = $path;
        $written = @fwrite($file, $bytes);
        $closed = @fclose($file);
        if ($written !== strlen($bytes) || !$closed) {
            throw new LocalizedException(__('Could not write a complete catalog volume.'));
        }
    }
}
