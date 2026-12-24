<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Queue;

use KramKit\PdfStudio\Model\Documents;
use KramKit\PdfStudio\Model\Invoice\Service;
use KramKit\PdfStudio\Model\Source;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Psr\Log\LoggerInterface;

class Worker
{
    public function __construct(
        private Repository $jobs,
        private Journal $journal,
        private Access $access,
        private Policy $policy,
        private Source $source,
        private Selection $selection,
        private Documents $documents,
        private Service $electronic,
        private State $state,
        private LoggerInterface $logger
    ) {
    }

    /** One claim per run limits resource consumption on shared cron pools. */
    public function run(): string
    {
        $this->jobs->maintain();
        $job = $this->jobs->claim();
        if (!$job) {
            return 'idle';
        }
        return $this->journal->scoped(fn() => $this->build($job));
    }

    private function build(array $job): string
    {
        $type = $job['kind'];
        $format = $job['format'];
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
        $files = [];
        $ownsDirectory = false;
        $archive = null;
        $reason = 'access';
        try {
            $records = json_decode($job['selection'], true, 8, JSON_THROW_ON_ERROR);
            $this->policy->validate($type, $format, $records);
            if (!$this->access->worker((int)$job['owner_id'], $type, $format)) {
                $this->jobs->fail($job, 'access');
                return 'failed';
            }
            $reason = 'changed';
            if (Policy::origin($type) === 'product') {
                $this->selection->records('product', array_column($records, 'id'), (int)$records[0]['store']);
            }
            $reason = 'file';
            if (!mkdir($directory, 0700)) {
                throw new \RuntimeException('Print directory unavailable.');
            }
            $ownsDirectory = true;
            $path = $directory . '/documents.zip';
            $files[] = $path;
            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
                throw new \RuntimeException('Archive unavailable.');
            }
            $archive = $zip;
            $progress = $bytes = 0;
            $groups = array_chunk($records, $format === 'bundle' && $type !== 'packet' ? 25 : 1);
            foreach ($groups as $index => $group) {
                $reason = 'changed';
                $entities = [];
                foreach ($group as $row) {
                    $entity = $this->source->load(Policy::origin($type), (int)$row['id'], (int)$row['store']);
                    if ((int)$entity->getStoreId() !== (int)$row['store']) {
                        throw new \RuntimeException('The store assignment changed.');
                    }
                    $entities[] = $entity;
                }
                $reason = 'render';
                $electronic = isset(Service::FORMATS[$format]);
                $content = $this->state->emulateAreaCode(Area::AREA_FRONTEND, function () use ($electronic, $format, $type, $entities) {
                    if ($electronic) {
                        return $this->electronic->export($format, $entities[0]);
                    }
                    return $type === 'pickrun' ? $this->documents->consolidatedPick($entities)
                        : $this->documents->render($type, $entities);
                });
                $bytes += strlen($content);
                if ($bytes > Policy::MAX_BYTES) {
                    throw new \LengthException('Print job size limit reached.');
                }
                $file = $directory . '/' . $index;
                $files[] = $file;
                $name = match (true) {
                    $electronic => $this->electronic->filename($format, $entities[0]),
                    $type === 'packet' => $this->documents->filename($type, $entities[0]),
                    $format === 'bundle' => $type . '-batch.pdf',
                    default => $this->documents->filename($type, $entities[0])
                };
                $reason = 'file';
                $entry = sprintf('%03d-', $index + 1) . preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
                if (!$content || file_put_contents($file, $content) !== strlen($content) || !$archive->addFile($file, $entry)) {
                    throw new \RuntimeException('The archive entry could not be written.');
                }
                unset($content);
                $progress += count($group);
                if (!$this->jobs->progress($job, $progress)) {
                    return 'cancelled';
                }
            }
            $complete = $archive->close();
            $archive = null;
            if (!$complete) {
                throw new \RuntimeException('The archive could not be completed.');
            }
            $reason = 'access';
            $this->policy->validate($type, $format, $records);
            if (!$this->access->worker((int)$job['owner_id'], $type, $format)) {
                $this->jobs->fail($job, 'access');
                return 'failed';
            }
            $reason = 'file';
            return $this->jobs->finish($job, $path) ? 'ready' : 'cancelled';
        } catch (\Throwable $e) {
            $this->jobs->fail($job, $e instanceof \LengthException ? 'size' : $reason);
            $this->logger->warning('PDF Studio print job failed.', ['job' => (int)$job['job_id'], 'error_type' => $e::class]);
            return 'failed';
        } finally {
            if ($archive !== null) {
                $archive->unchangeAll();
                $archive->close();
            }
            if ($ownsDirectory) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
                rmdir($directory);
            }
        }
    }
}
