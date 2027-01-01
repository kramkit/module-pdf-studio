"""Forward PDF Studio jobs on a private Unix socket to an allowlisted local CUPS queue."""

import argparse
import os
from pathlib import Path
import re
import signal
import socketserver
import subprocess

QUEUE = re.compile(r"[A-Za-z0-9][A-Za-z0-9_.-]{0,62}")


class Job(socketserver.StreamRequestHandler):
    timeout = 15

    def handle(self):
        header = self.rfile.readline(128)
        match = re.fullmatch(rb"([1-9][0-9]{0,9}) ([A-Za-z0-9_.-]{1,63}) ([1-9][0-9]{0,6})\n", header)
        if not match:
            self.wfile.write(b"rejected\n")
            return
        job, printer, size = match.groups()
        printer, size = printer.decode("ascii"), int(size)
        if printer not in self.server.printers or size > 8 * 1024 * 1024:
            self.wfile.write(b"rejected\n")
            return
        payload = self.rfile.read(size)
        if len(payload) != size or not payload.startswith(b"%PDF-"):
            self.wfile.write(b"rejected\n")
            return
        try:
            result = subprocess.run(
                ["/usr/bin/lp", "-h", "localhost", "-d", printer, "-t", "PDF Studio " + job.decode(), "--", "-"],
                input=payload, timeout=15, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, check=False
            )
        except (FileNotFoundError, PermissionError):
            self.wfile.write(b"unavailable\n")
            return
        except (OSError, subprocess.TimeoutExpired):
            self.wfile.write(b"uncertain\n")
            return
        self.wfile.write(b"submitted\n" if result.returncode == 0 else b"uncertain\n")


def serve(path, printers):
    folder = path.parent
    if not path.is_absolute() or not folder.is_dir() or folder.is_symlink():
        raise ValueError("Choose an owned private directory with mode 0700.")
    directory = folder.stat()
    if directory.st_uid != os.geteuid() or directory.st_mode & 0o077:
        raise ValueError("Choose an owned private directory with mode 0700.")
    if not all(QUEUE.fullmatch(queue) for queue in printers):
        raise ValueError("Choose valid destination names.")
    os.umask(0o077)
    stopping = False

    def stop(signum, frame):
        nonlocal stopping
        stopping = True

    previous_handler = signal.signal(signal.SIGTERM, stop)
    try:
        with socketserver.UnixStreamServer(str(path), Job) as server:
            server.printers = set(printers)
            server.timeout = 0.5
            try:
                while not stopping:
                    server.handle_request()
            finally:
                path.unlink(missing_ok=True)
    finally:
        signal.signal(signal.SIGTERM, previous_handler)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--socket", default="/var/run/kramkit-pdf/agent.sock", type=Path)
    parser.add_argument("--printer", action="append", required=True)
    args = parser.parse_args()
    serve(args.socket, args.printer)
