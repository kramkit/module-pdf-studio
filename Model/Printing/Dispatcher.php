<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Printing;

class Dispatcher
{
    public function __construct(private Cups $cups, private PrintNode $printNode, private LocalAgent $agent)
    {
    }

    public function send(array $job, string $pdf): array
    {
        $transport = $job['transport'];
        $printer = $job['printer'];
        if (!Rules::validPrinter($transport, $printer)) {
            return ['failed', 'invalid_printer', ''];
        }
        return match ($transport) {
            'agent' => $this->agent->send($printer, $pdf, (int)$job['job_id']),
            'cups' => $this->cups->send($printer, $pdf, (int)$job['job_id']),
            'printnode' => $this->printNode->send($printer, $pdf, (int)$job['job_id'], (int)$job['store_id'])
        };
    }
}
