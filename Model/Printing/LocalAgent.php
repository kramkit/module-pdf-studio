<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Printing;

/** Send a single document through a deployment-controlled local Unix socket. */
class LocalAgent
{
    public function __construct(private string $socketPath = '/var/run/kramkit-pdf/agent.sock')
    {
    }

    public function send(string $printer, string $pdf, int $id): array
    {
        $directory = dirname($this->socketPath);
        if (!Rules::validPrinter('agent', $printer) || $id < 1 || !str_starts_with($pdf, '%PDF-')
            || strlen($pdf) > 8388608 || !str_starts_with($this->socketPath, '/')) {
            return ['failed', 'agent_request', ''];
        }
        if (!is_dir($directory) || (fileperms($directory) & 0077) !== 0 || is_link($directory)
            || is_link($this->socketPath) || !file_exists($this->socketPath)) {
            return ['retry', 'agent_unavailable', ''];
        }
        $socket = @stream_socket_client('unix://' . $this->socketPath, $number, $message, 3);
        if (!$socket) {
            return ['retry', 'agent_unavailable', ''];
        }
        try {
            stream_set_timeout($socket, 22);
            $message = $id . ' ' . $printer . ' ' . strlen($pdf) . "\n" . $pdf;
            $length = strlen($message);
            for ($offset = 0; $offset < $length; $offset += $sent) {
                $sent = @fwrite($socket, substr($message, $offset, 65536));
                if (!$sent) {
                    return ['uncertain', 'agent_interrupted', ''];
                }
            }
            return match (fgets($socket, 40)) {
                "submitted\n" => ['submitted', '', 'agent-' . $id],
                "rejected\n" => ['failed', 'agent_rejected', ''],
                "unavailable\n" => ['retry', 'agent_unavailable', ''],
                default => ['uncertain', 'agent_unverified', '']
            };
        } finally {
            fclose($socket);
        }
    }
}
