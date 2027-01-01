<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Queue;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\LocalizedException;

class History
{
    public const CHANNELS = [
        'queue' => 'Background', 'admin' => 'Admin', 'cli' => 'Command line', 'email' => 'Sales email',
        'account' => 'Customer account', 'storefront' => 'Storefront', 'preview' => 'Record preview'
    ];
    public const STATES = [
        'queued' => 'Queued', 'started' => 'Started', 'running' => 'Running', 'ready' => 'Ready',
        'generated' => 'Generated', 'failed' => 'Failed', 'cancelled' => 'Cancelled',
        'retried' => 'Retried', 'downloaded' => 'Downloaded', 'expired' => 'Expired', 'removed' => 'Removed'
    ];
    public const FORMATS = [
        'pdf' => 'PDF', 'bundle' => 'Combined PDF', 'facturx' => 'Factur-X PDF',
        'facturx_xml' => 'Factur-X XML', 'xrechnung' => 'XRechnung XML'
    ];

    public function __construct(private Access $access, private Journal $journal, private RequestInterface $request)
    {
    }

    public function filters(): array
    {
        $result = [];
        foreach (['kind', 'channel', 'status', 'format', 'job_id', 'from', 'to'] as $name) {
            $value = $this->request->getParam($name);
            if (is_string($value) && preg_match('/\A[a-z0-9_-]{1,24}\z/', $value)) {
                $result[$name] = $value;
            }
        }
        return $result;
    }

    public function rows(int $page, int $limit = 26): array
    {
        $owner = $this->access->owner();
        return $this->journal->events($this->access->audit() ? null : $owner, $this->filters(), ($page - 1) * 25, $limit);
    }

    public function mailFailures(): int
    {
        return $this->access->audit()
            ? count($this->journal->events(null, ['channel' => 'email', 'status' => 'failed'], 0, 101))
            : 0;
    }

    public static function csv(array $rows): string
    {
        if (count($rows) > 5000) {
            throw new LocalizedException(__('Narrow the history filters to 5,000 events or fewer.'));
        }
        $columns = ['event_id', 'created_at', 'channel', 'status', 'kind', 'format', 'total', 'bytes', 'owner_id', 'job_id'];
        $stream = fopen('php://memory', 'w+b');
        try {
            fputcsv($stream, $columns, ',', '"', '');
            foreach ($rows as $row) {
                $values = [];
                foreach ($columns as $key) {
                    $value = (string)$row[$key];
                    $values[] = preg_match('/^[\s=+@-]/', $value) ? "'" . $value : $value;
                }
                fputcsv($stream, $values, ',', '"', '');
            }
            rewind($stream);
            return stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }
}
