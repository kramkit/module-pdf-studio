<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Printing;

use Symfony\Component\Process\Process;

class Cups
{
    public function send(string $printer, string $pdf, int $id): array
    {
        if (!is_executable('/usr/bin/lp')) {
            return ['retry', 'cups_unavailable', ''];
        }
        $process = new Process(['/usr/bin/lp', '-h', 'localhost', '-d', $printer, '-t', 'PDF Studio job ' . $id, '--', '-'],
            null, ['LC_ALL' => 'C'], $pdf, 15);
        $output = '';
        $process->run(static function (string $stream, string $bytes) use (&$output): void {
            if ($stream === Process::OUT) {
                $output .= substr($bytes, 0, max(0, 1024 - strlen($output)));
            }
        });
        if (!$process->isSuccessful()) {
            return ['uncertain', 'cups_handoff_failed', ''];
        }
        preg_match('/request id is ([A-Za-z0-9_.-]{1,90})/', $output, $match);
        return ['submitted', '', $match[1] ?? ''];
    }
}
