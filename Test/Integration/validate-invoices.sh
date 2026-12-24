#!/usr/bin/env bash
# Run from the Magento root with local validation tools and synthetic documents.
set -euo pipefail
: "$KOSIT_JAR" "$KOSIT_CONFIG" "$MUSTANG_JAR"
test -f "$KOSIT_JAR" && test -f "$KOSIT_CONFIG/scenarios.xml" && test -f "$MUSTANG_JAR" || exit 1
work=$(mktemp -d)
trap 'rm -f -- "$work"/*; rmdir -- "$work"' EXIT
for kind in invoice creditmemo; do
    command=(php bin/magento kramkit:pdf:invoice)
    if [[ $kind == creditmemo ]]; then command+=(--creditmemo-sample); fi
    "${command[@]}" --format=xrechnung --output="$work/$kind.xml"
    "${command[@]}" --format=facturx_xml --output="$work/$kind-fx.xml"
    "${command[@]}" --format=facturx --output="$work/$kind.pdf"
    (
        cd "$work"
        php -r '
        $xml = file_get_contents($argv[1]."-fx.xml");
        $pdf = file_get_contents($argv[1].".pdf");
        $code = $argv[1] === "invoice" ? "380" : "381";
        if (substr_count($pdf, "/Type /EmbeddedFile") !== 1 || !str_contains($pdf, gzcompress($xml))
            || !str_contains($xml, "<ram:TypeCode>$code</ram:TypeCode>")) {
            throw new RuntimeException("Unexpected attachment or document type.");
        }' "$kind"
        java -Xmx384m -jar "$KOSIT_JAR" -s "$KOSIT_CONFIG/scenarios.xml" -r "$KOSIT_CONFIG" "$kind.xml" > checks.log 2>&1 || {
            cat checks.log
            exit 1
        }
        grep -E 'Acceptable: +1 +Rejected: +0' checks.log
        java -Xmx384m -jar "$MUSTANG_JAR" --disable-file-logging --action validate --source "$kind.pdf" > hybrid.log 2>&1 || {
            cat hybrid.log
            exit 1
        }
        grep -q 'PDF:valid XML:valid' hybrid.log
        grep -q 'profileName="PDF/A-3b validation profile".*isCompliant="true"' hybrid.log
        echo "PASS $kind Factur-X XML, matching attachment, PDF/A-3b and XRechnung"
    )
done
