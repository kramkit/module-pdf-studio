"""Run installed KoSIT or Mustang validators in an isolated private working directory."""

import argparse
import os
from pathlib import Path
import re
import subprocess
import tempfile


def validate(source, profile):
    source = source.resolve(strict=True)
    if profile == "xrechnung":
        jar = Path(os.environ["KOSIT_JAR"]).resolve(strict=True)
        rules = Path(os.environ["KOSIT_CONFIG"]).resolve(strict=True)
        options = ["-s", str(rules / "scenarios.xml"), "-r", str(rules)]
        checks = [r"Acceptable:\s+1\s+Rejected:\s+0"]
        name = "document.xml"
    else:
        jar = Path(os.environ["MUSTANG_JAR"]).resolve(strict=True)
        options = ["--disable-file-logging", "--action", "validate", "--source"]
        name = "document.pdf" if profile == "facturx" else "document.xml"
        checks = ([r"PDF:valid XML:valid", r'profileName="PDF/A-3b validation profile".*isCompliant="true"']
                  if profile == "facturx" else [r'<summary status="valid"'])
    with tempfile.TemporaryDirectory() as work:
        if not source.is_file() or source.stat().st_size > 16 * 1024 * 1024:
            raise ValueError("Select a regular file up to 16 MiB.")
        (Path(work) / name).write_bytes(source.read_bytes())
        result = subprocess.run(
            ["java", "-Xmx384m", "-jar", str(jar), *options, name],
            cwd=work, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=180, check=False
        )
        report = result.stdout.decode("utf-8", errors="replace")
        if result.returncode or not all(re.search(check, report) for check in checks):
            raise SystemExit("Validation failed. Inspect the document with the selected local validator.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("profile", choices=("xrechnung", "facturx", "facturx_xml"))
    parser.add_argument("source", type=Path)
    args = parser.parse_args()
    validate(args.source, args.profile)
    print("PASS", args.profile)
