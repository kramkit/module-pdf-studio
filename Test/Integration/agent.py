"""Exercise the PHP transport against the real socket handler without invoking CUPS."""

from pathlib import Path
import socketserver
import subprocess
import sys
import tempfile
import threading
import time
from unittest import mock

module = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(module / "tools"))
from print_agent import Job

run = subprocess.run
client = r"""
require $argv[1].'/Model/Printing/Rules.php';
require $argv[1].'/Model/Printing/LocalAgent.php';
$agent = new KramKit\PdfStudio\Model\Printing\LocalAgent($argv[2]);
echo $agent->send($argv[3], '%PDF-fixture', 21)[0];
"""
with tempfile.TemporaryDirectory(dir="/tmp") as work:
    path = work + "/agent.sock"

    def dispatch(queue):
        return run(["php", "-r", client, str(module), path, queue],
                   check=True, capture_output=True, timeout=10).stdout

    assert dispatch("fixture") == b"retry"
    with socketserver.UnixStreamServer(path, Job) as server, mock.patch("print_agent.subprocess.run") as handoff:
        server.printers = {"fixture"}
        handoff.return_value.returncode = 0
        worker = threading.Thread(target=server.serve_forever, daemon=True)
        worker.start()
        try:
            assert dispatch("other") == b"failed"
            handoff.assert_not_called()
            assert dispatch("fixture") == b"submitted"
            assert handoff.call_args.kwargs["input"] == b"%PDF-fixture"
            assert handoff.call_args.args[0][4] == "fixture"
            handoff.return_value.returncode = 1
            assert dispatch("fixture") == b"uncertain"
            handoff.side_effect = FileNotFoundError
            assert dispatch("fixture") == b"retry"
            handoff.side_effect = subprocess.TimeoutExpired("lp", 15)
            assert dispatch("fixture") == b"uncertain"
        finally:
            server.shutdown()
            worker.join()

with tempfile.TemporaryDirectory(dir="/tmp") as work:
    path = Path(work) / "agent.sock"
    command = [sys.executable, str(module / "tools" / "print_agent.py"), "--socket", str(path), "--printer", "fixture"]
    for _ in range(2):
        with subprocess.Popen(command) as agent:
            try:
                deadline = time.monotonic() + 5
                while not path.is_socket():
                    assert agent.poll() is None and time.monotonic() < deadline, "Agent did not start"
                    time.sleep(0.01)
            finally:
                agent.terminate()
                try:
                    agent.wait(timeout=3)
                except subprocess.TimeoutExpired:
                    agent.kill()
                    raise
        assert agent.returncode == 0 and not path.exists(), "Orderly shutdown did not remove the socket"

print("PASS agent allowlist, exact bytes, retryable outages, uncertain handoffs and service restarts")
