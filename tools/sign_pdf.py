"""Sign a private PDF copy offline using pyHanko and a local PKCS#12 credential."""

import argparse
import getpass
import io
import os
from pathlib import Path
import sys

from pyhanko.keys import load_certs_from_pemder
from pyhanko.pdf_utils.incremental_writer import IncrementalPdfFileWriter
from pyhanko.pdf_utils.reader import PdfFileReader
from pyhanko.sign import fields, signers
from pyhanko.sign.validation import validate_pdf_signature
from pyhanko_certvalidator import ValidationContext


def sign(source, output, identity, trust, password):
    if identity.stat().st_mode & 0o077 or identity.is_symlink():
        raise ValueError("Use a private PKCS#12 file.")
    signer = signers.SimpleSigner.load_pkcs12(str(identity), passphrase=password)
    if not signer:
        raise ValueError("Cannot load the signing identity.")
    # mPDF can end at the final EOF marker. Separate it from the first incremental object.
    data = source.read_bytes()
    if not data.endswith((b"\n", b"\r")):
        data += b"\n"
    with io.BytesIO(data) as stream:
        writer = IncrementalPdfFileWriter(stream)
        if writer.prev.embedded_signatures:
            raise ValueError("Use an unsigned original.")
        meta = signers.PdfSignatureMetadata(
            field_name="DocumentSignature", md_algorithm="sha256", subfilter=fields.SigSeedSubFilter.PADES
        )
        result = io.BytesIO()
        signers.sign_pdf(writer, meta, signer=signer, output=result)
    result.seek(0)
    signature, = PdfFileReader(result).embedded_signatures
    context = ValidationContext(
        trust_roots=list(load_certs_from_pemder([str(trust)])), allow_fetching=False
    )
    status = validate_pdf_signature(signature, signer_validation_context=context)
    if not status.bottom_line or status.coverage.name != "ENTIRE_FILE":
        raise ValueError("The signed file failed validation against the supplied trust roots.")
    fd = os.open(output, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    try:
        with os.fdopen(fd, "wb") as stream:
            stream.write(result.getbuffer())
            stream.flush()
            os.fsync(stream.fileno())
    except BaseException:
        output.unlink(missing_ok=True)
        raise


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("source", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--identity", type=Path, required=True)
    parser.add_argument("--trust", type=Path, required=True)
    parser.add_argument("--password-stdin", action="store_true", help="Read one line from a private pipe")
    args = parser.parse_args()
    secret = (sys.stdin.buffer.readline().rstrip(b"\r\n") if args.password_stdin
              else getpass.getpass("PKCS#12 password: ").encode())
    sign(args.source, args.output, args.identity, args.trust, secret)
    print("Signed copy verified against the supplied trust roots.")
