# Verification scope

## Version 1.0.0

Local acceptance used isolated Magento Open Source installations. The table lists the PHP runtime used for the production build and tests. A production build here means dependency injection compilation, deployment of en_US static assets for Magento Backend and Luma, and execution in Magento production mode on a local server.

| Magento Open Source | PHP | PHPUnit | Tests | Assertions |
| --- | --- | --- | ---: | ---: |
| 2.4.8-p5 | 8.4.18 | 10.5.67 | 244 | 1,333 |
| 2.4.9 | 8.4.18 | 12.5.50 | 244 | 1,465 |
| 2.4.9 | 8.5.3 | 12.5.50 | 244 | 1,465 |

Both Magento versions were installed on fresh databases and upgraded separately from 0.6.0 using PHP 8.4.18. On each upgrade all twelve published profiles, twelve pending drafts and their routes were retained. The 2.4.8-p5 check used a local Composer package repository with KramKit Core and AI Assistant 0.1.1. The 2.4.9 check used an app/code installation with additional KramKit modules. The nine tables, encryption round trip, sample renders and recent successes of both cron jobs are checked with the strict readiness command. The print fixture also exercises a missing destination worker with the batch worker still active.

- In Magento 2.4.9 Admin a changed sample title appeared in Live Preview. An exact invoice lookup rendered a private PDF, and Document Center recorded the record preview. Warehouse Picking loaded the selected store and source. In production mode a newly created invoice draft saved with the keyboard shortcut, retained its title across a reload and rendered that title in Live Preview.
- Native Magento ACL checks covered separate editor, publisher, print and settings roles. The worker rejected missing grants, a revoked permission and a disabled account. The six optional field providers were tested with their corresponding modules installed, including protected checkout data, approval ordering, package counts and store isolation.
- Authenticated HTTP requests for PDF, XRechnung, Factur-X and Factur-X XML returned identical bytes through REST and GraphQL. An unrelated customer and a guest were denied each format. The invoice sender and the asynchronous invoice handler each delivered a message to a local mail capture. Both attachments matched the archived PDF byte for byte.
- The storefront order page offered all four enabled invoice downloads to the owner in production mode. The files matched the issued originals and responses were private and non-cacheable. Another customer, a signed-out visitor and malformed identifiers received HTTP 404.
- A loopback IPP printer accepted the issued invoice without changing its bytes. This used an IPP test client. The agent fixture separately covered socket framing, queue restrictions, retry decisions, uncertain handoffs and restart after shutdown. PrintNode responses were simulated.

### Additional coverage from the 1.0 development cycle

- The six JavaScript suites exercised the editor, document model, presets, paper geometry, Canvas and pointer interactions. A browser harness with synthetic data checked the 25 thumbnails, full screen, collection selection, Canvas at 150%, text editing and live refresh of a five-page proof with 100 items. The Magento controller fixture verified the editor frame policy. Record lookup, Brand Kit publication conflicts and archive operations ran as separate Magento fixtures.
- Rendered and parsed 300 collection and document combinations. Checked the dimensions of both thermal presets and downloaded PDF and ZPL from the stock action. The warehouse fixture covered source scope, allocation, shortages, scanning and absence of inventory writes. The socket fixture used the real agent with the CUPS subprocess replaced by a test double. No physical print was requested.
- The catalog fixture opened linked contents through Magento's Zend PDF parser. Independent checks verified page destinations and decoded the three product links on a representative page after a Zend round trip. Native indexed price reads and bounded selection were checked independently.
- The stress fixture processed 250 receipts in ten groups, checked the page counts, verified the archive and rolled back its sales data. The automatic print fixture verified deduplication, claims, failed retries and uncertain handoffs. Sales email checks used a transport that cannot deliver mail.
- Customer service checks covered ownership, hidden orders, disabled formats, guest and cross-store denial and exact returned bytes. Guest HTTP requests to both API routes were denied. Issued originals survived design changes. The electronic archive fixture verified XML-first and PDF-first issue, conflicting payloads, private extraction, credit notes and confirmed purge.
- KoSIT 1.6.3 with the 2026-08-31 XRechnung 3.0.2 rules and Mustangproject 2.27.0 checked synthetic invoices and credit notes. The extended invoice used multiple VAT rates, an explicit unit, buyer GLN, a billing period and an allocated payment. Its XRechnung XML, Factur-X XML and hybrid passed. A copy signed with pyHanko 0.38.3 and a temporary test identity retained the original byte prefix and passed the hybrid check.

**Deployment limits.** These checks cover the stated Magento Open Source combinations and synthetic fixtures. Verify real ERP inputs, recipient rules, trusted signing credentials, external mail delivery, production themes, hardware, barcode readers and any live PrintNode or Peppol connection at the target store. No external delivery or physical printing was performed. The historical results below describe earlier releases.

## Historical scope

Release candidate 0.6.0 was exercised on isolated Magento Open Source 2.4.8-p5 and 2.4.9 installations with PHP 8.4.18, mPDF 8.3.2 and the QR adapter 1.2.2. The 2.4.9 developer installation was also tested with PHP 8.5.3. Composer dependencies are external to the module archive. The build does not certify other Magento releases, commerce editions, PHP combinations or invoice regulations.

## Repeatable checks

From the Magento root after installation, run the following in a disposable development environment. Generate factories with Magento dependency injection compilation before running PHPUnit. The tests use the generated sales collection and admin user factories. The scripts exercise profile changes and synthetic sales records in database transactions. They verify rollback. The designer, catalog, invoice and credit memo fixtures require developer mode. Run the jobs checks with a single database connection for sales and the default resource, an empty print queue and an active test operator authorized for order and electronic credit memo printing. The optional `--stress` flag on the jobs fixture raises the gift receipt run from 26 orders to 250. The optional `--all-types` run needs an existing test product assigned to the default store and a test operator with access to all five source grids. Use a disposable store because auto-increment counters can advance.

```sh
module=app/code/KramKit/PdfStudio
vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php --do-not-cache-result "$module/Test"
node "$module/Test/Ui/model.test.js"
node "$module/Test/Ui/canvas.test.js"
node "$module/Test/Ui/recipes.test.js"
node "$module/Test/Ui/thermal.test.js"
python3 -B "$module/Test/Integration/agent.py"
php "$module/Test/Integration/lookup.php"
php "$module/Test/Integration/brands.php"
php "$module/Test/Integration/warehouse.php"
php "$module/Test/Integration/printing.php"
php "$module/Test/Integration/roles.php"
php "$module/Test/Integration/electronic-archive.php"
php "$module/Test/Integration/evidence.php"
php "$module/Test/Integration/collections.php" --all
php "$module/Test/Integration/catalog.php"
php "$module/Test/Integration/styles.php"
php "$module/Test/Integration/mail.php"
php "$module/Test/Integration/archive.php"
php "$module/Test/Integration/stock.php" EXAMPLE-SKU 1
php "$module/Test/Integration/designer.php"
php "$module/Test/Integration/verify.php"
php "$module/Test/Integration/invoices.php"
php "$module/Test/Integration/credits.php" --jobs --all-types
php "$module/Test/Integration/credits.php" --jobs --cron --all-types --stress
php "$module/Test/Integration/commands.php"
bin/magento kramkit:pdf:check --store=default --published --readiness
bin/magento setup:db:status
```

For the optional integration suite, enable Request Quote, Gift Cards, EU VAT, Checkout Fields, Order Editor and Shipment Tracking on the disposable installation. Apply their schemas and run `php "$module/Test/Integration/ecosystem.php"`. The role and integration fixtures use temporary records inside rolled-back transactions.

Replace `EXAMPLE-SKU` and `1` with a salable simple product and its store ID. Run the rendering command again for each active store code. Verify that the selected store has a configured frontend theme and complete static assets.

The interactive editor test uses Node.js, jsdom 24 and jQuery 3.7. Install them outside the application. This fixture uses synthetic data and a simulated request so it cannot save a profile or contact the store.

~~~sh
tools=$(mktemp -d)
trap 'rm -rf -- "$tools"' EXIT
npm install --prefix "$tools" --no-fund --no-audit --ignore-scripts jsdom@24 jquery@3.7.1
NODE_PATH="$tools/node_modules" node "$module/Test/Ui/canvas-interactions.test.js"
php "$module/Test/Integration/editor.php" | NODE_PATH="$tools/node_modules" node "$module/Test/Ui/editor.test.js"
~~~

### Storefront and API regression checks

Use two synthetic customers in a disposable store. Create a visible order with an invoice for the first customer and enable the relevant account formats for that store view. Turn on original preservation before the first download if comparing files.

1. Sign in as the owner and open the order detail page. Download each enabled invoice format. Check the filename, media type and private, no-store cache policy.
2. Open the same download URLs as the other customer and in a signed-out session. Both must receive a missing page without invoice bytes or a server error. Repeat with a malformed document ID.
3. Request the same formats using the customer REST service and GraphQL mutation. Decode the responses and compare them with the issued originals. Check each request again without authorization, with the second customer and from a different store view.
4. In the Admin editor, start a new invoice, edit the title, save a draft using the keyboard and reload. Check the draft title and sample proof. Choose a permitted invoice, check its proof, then switch back to the sample and verify that no record data remains on the page.

## Release checks in 0.6.0

| Magento Open Source | PHP | PHPUnit | Tests | Assertions |
| --- | --- | --- | ---: | ---: |
| 2.4.8-p5 | 8.4.18 | 10.5.67 | 211 | 1,166 |
| 2.4.9 | 8.4.18 | 12.5.50 | 211 | 1,254 |
| 2.4.9 | 8.5.3 | 12.5.50 | 211 | 1,254 |

- Each clean installation passed the schema status check. The production-mode run covered dependency injection compilation, en_US admin static deployment, the dedicated cron group, strict readiness, all 12 default documents and a salable stock download. Delivery remained disabled. A separate shared development installation reported an unrelated pending table. The module checks passed there, but that installation was excluded from the clean schema result.
- The developer fixtures passed 32 designer checks, 10 catalog and duplex checks, 20 sales checks, 10 invoice checks, 16 archive checks, four stock checks, 11 mail checks and 78 checks in the credit memo and queue stress run. The latter included 250 synthetic gift receipts. Profile writes and sales fixtures were rolled back.
- The test of admin actions covered draft saving, denied publication and withdrawal, record preview denial, publication, history and withdrawal with simulated permissions. The DOM test covered recipe search, undo, sample rendering and cancellation, record switching, alignment, width errors, sorting, footer editing and request timeout. The embedded PDF viewer still needs a browser check under the target admin content security policy.
- The print matrix rendered four sales types in eight styles and both A4 orientations. The 64 documents retained their expected dimensions and each fit a single page for the supplied sample. The label fixture checked one billing cut line, paired addresses and shipping with a gift message. A separate product run printed five local products with images on A5 sheets after a numbered cover.
- The email fixture used Magento email and MIME implementations with a transport that cannot send. It preserved existing attachment order, a single multipart container, body alternatives, separate copies and envelope-only Bcc recipients. Actual mail delivery was outside this test.
- KoSIT 1.6.3 with the 2026-08-31 XRechnung 3.0.2 rules accepted the synthetic invoice and credit note. Mustangproject 2.27.0 and embedded veraPDF validated both hybrid PDFs, including PDF/A-3b. The test matched each embedded XML document to its standalone export.

## Previous local results

- The PHP suite passed 173 tests and 1,113 assertions. It exercises ownership, order visibility, private download responses, nested email contexts, independent attachment failures, mixed native eligibility, profile validation, rule selection, media constraints, quantities, persisted adjustments and mixed page sizes.
- The original Magento integration script passed 20 checks. It covers partial invoice, shipment and refund lines, configured totals, native PDF compatibility, fulfillment quantities, store restoration, rule simulation, publication, revision conflicts and transaction cleanup.
- The rendering command parsed all 12 document types in each of two store views. The regression test repeated all 24 cases with translation caching disabled in the test process to exercise the Luma parent theme and Hyvä fallback paths. Sample layouts included a multi-page invoice and an eight-design booklet with portrait, landscape and A5 pages. The last two pages show the additional importable invoice and shipment profiles.
- A local order and product rendered successfully. A disabled in-memory product failed its visibility gate. A real Magento MIME message retained the original body and gained a PDF in an isolated transport test. No customer message was sent.
- Magento loaded the admin template data and configuration, and the five grid definitions included the additional actions. Actions were hidden with delivery disabled. The workspace was tested in an isolated desktop browser with sample data, including changing the document type, choosing a theme, moving a column with the keyboard and opening a generated PDF.
- The local admin sign-in required two-factor setup. End-to-end signed-in admin saves, browser downloads from a live customer session and actual SMTP delivery remain staging checks.

## Fulfillment and operations in 0.5.0

- An isolated Magento 2.4.9 installation compiled dependency injection and built the Magento backend static assets for `en_US`. All five PDF Studio commands registered with compiled configuration. In production mode, the rendering check passed 12 document previews and four readiness checks against the local test database with delivery disabled. This exercise did not deploy to a merchant environment.

- The isolated Chrome editor test searched recipes, chose a dispatch profile, selected a tracking barcode, enabled gift messages, added an item column, attached a PDF insert, opened a two-page proof and saved a draft. Inserting a selected-field placeholder and undoing it restored the saved state. Another pass resolved an overlapping QR layer with **Move above labels**, saved the revision and verified a column move in the illustration, generated PDF and validated HTML row preset. The harness used synthetic data and session storage. Magento controllers and storage were exercised separately.
- The archive fixture passed 16 checks, including invoice identity after a template change, native PDF output, private CLI export, permanent purge and rollback. The stock fixture passed four checks against a website stock, its actual salable quantity and an admin product listing POST selection.
- The designer fixture passed 24 checks across eight importable examples. It rejected a layer crossing the reserved label area and verified that an ordinary PDF insert was absent from the hybrid output. A long dispatch proof kept a four-line footer above the cut line on all seven pages. A separate 100-line landscape test checked two detachable labels on 36 pages.
- A render test exercised all 13 built-in font choices and one temporary brand font. All 38 barcode options produced marks in the PDF. Software decoding confirmed 30 expected payloads from rasterized output. Code 11, MSI, MSI with Mod 11 and the five postal options received vector checks only. Physical scanning and postal acceptance remain deployment checks.
- The command fixture rendered all 12 document types on each of two active store views and verified the storage and encryption checks. Before the worker ran, the strict check reported the missing scheduler success. Running the isolated `kramkit_pdf_studio` group through Magento cron produced a successful entry. The subsequent `--require-cron` check passed. The test did not install a recurring operating-system schedule.
- Two local runs of 250 simple gift receipts produced ten 25-page PDFs each. Processing through ZIP extraction took 16.69 and 8.68 seconds. Peak process memory was 175.9 MiB in both runs. These are local observations with one worker and synthetic data.

## Earlier designer and label regression coverage

- The Magento designer fixture passed 20 checks. The admin preview controller validated and rendered all seven JSON examples, including four older profiles. The editor block loaded the attribute catalog and omitted the PDF bytes from the initial profile list. Two drafts kept separate artwork. The fixture also checked a rejected HTML fragment, the matching hybrid attachment and rollback.
- The credit memo fixture verified the selected document number and original item type. Its regular PDF data grouped the partial refund tax at 7% and 20%. The higher rate included 0.80 in refunded shipping tax. A separate unit test checked the fallback to the recorded aggregate when the amounts did not reconcile.
- The editor scripts ran in an isolated browser harness using synthetic data, the module renderer and a temporary draft store. Checks covered moving and resizing a layer from the keyboard, duplication, undo, variable placement, the attribute picker, the repeated-row template and both tax presentations. The browser imported the dispatch profile and opened the corresponding PDF. A separate check copied its saved brand onto an invoice, confirmed that the document type stayed intact and used Undo to restore the prior design. The invoice illustration showed the order status, seller VAT ID, both price columns, both subtotals and the tax group. A 390 × 844 viewport was checked for control visibility.
- The first 24-label preset overran the A4 height by 1 mm. Its top and bottom margins are now 9 mm. With three lines and the starting slot set to 24, the rendered PDF put one label at the bottom right and two on the next sheet. A unit case rejects the previous geometry. The 14-label grid was also exercised.
- A software scanner decoded the eight label formats and the two Canvas formats from PDF pages rasterized at 300 dpi. ZXing-C++ 3.2.2 reported the UPC-A sample as its 13-digit equivalent with a leading zero. Print on actual stock and test with the intended hardware before rollout.
- The four-page local proof covered a two-page dispatch record with separate letterheads, repeating header and signature area, a tax-inclusive and tax-exclusive invoice, and a partially used 24-label sheet. Fixed artwork can overlap flowing content. Check short and long documents at the intended size.

## Background printing, credit notes and stationery

- The credit memo and print queue integration fixture passed 74 checks in the admin area and 78 in the cron area with the larger selection. These runs overlap. Both use a rolled-back order, invoice, a mixed-rate partial refund and a shipping-only refund. The admin run also checks a native credit memo grid selection and the Magento jobs template using an isolated test viewer, including the fallback to ordinary PDFs for an unlinked memo. An active Magento role is checked separately by the worker.
- All 13 background PDF outputs passed, including a five-page order packet containing an order, an invoice, a shipment and two credit memos. Separate related-document printing returned one invoice, one packing slip and two refunds. The worker exported two credit notes in one ZIP. Their bytes matched the direct XML results. A separate 26-order run produced PDFs of 25 and 1 pages. Regular order, combined credit memo and hybrid archives opened successfully. Tests verified ownership, revoked delivery settings, expired files, lease invalidation, retry limits, stale work, missing records, three-chunk recovery, incomplete-file rejection, CSV scope and event cleanup. The registered cron schedule resolved to the default group every minute. A manual command reported idle with an empty queue. The job, encrypted chunk and event tables were empty after rollback.
- The browser harness used the admin editor scripts with synthetic data. Classic frame, Modern band, first and continuation pages, undo, electronic credit memo preflight, the format picker and a history filter were exercised. The job list used sample rows. The live customer account, signed-in admin session and physical mobile devices remain separate acceptance checks.
- A two-page dispatch manifest retained the reference, table headings, check column and footer. A styled credit note preserved its associated XML and passed the hybrid validation. The local installation rendered 12 document types in each of two active store views. The database status command reported every module up to date.

## Electronic invoice verification

The invoice integration fixture passed 10 checks. Magento loaded a synthetic invoice through its invoice repository, including the original order, billing address, payment, partial order allocation and persisted product and shipping tax records. The checks cover preflight, electronic delivery settings, XML generation, the hybrid PDF, open and paid balances, rejection of an unexplained adjustment, store restoration and rollback. The fixture allocates two of three ordered units. Separate unit cases cover fractional quantities.

The isolated editor test checked the amount panel, tax groups, role-aware sample previews, editing a callout, moving it, undo, redo, copying a saved block and editing a duplicate independently. The Magento preview controller returned successful responses for the data check, regular PDF, both CII variants and the hybrid PDF. An invalid format returned HTTP 422. A ZIP test used a real archive with test export bytes and confirmed that mixed ineligible selections block the whole archive.

For repeatable file checks, set absolute paths to a locally installed [KoSIT validator](https://github.com/itplr-kosit/validator/releases), the extracted [XRechnung rules](https://github.com/itplr-kosit/validator-configuration-xrechnung/releases) and [Mustangproject CLI](https://www.mustangproject.org/). The command uses the Magento CLI to generate invoice and credit note samples, checks the embedded XML against each standalone file and runs both validators locally. No files are sent to an external service.

~~~sh
export KOSIT_JAR=/opt/validation/validator.jar
export KOSIT_CONFIG=/opt/validation/xrechnung
export MUSTANG_JAR=/opt/validation/mustang.jar
bash app/code/KramKit/PdfStudio/Test/Integration/validate-invoices.sh
~~~

- For 0.5.0 KoSIT accepted both CLI sample types. Earlier checks also covered the custom credit note example. Mustangproject and embedded veraPDF validated the matching hybrid files. The XML in each credit note used type 381 and referenced the original invoice.
- KoSIT also accepted the partial and shipping-only credit notes exported from the transactional Magento fixture. Both hybrid PDFs passed Mustangproject and veraPDF. When no actual supply date was configured, the checks reported BR-DE-TMP-32 and an empty delivery group warning (PEPPOL-EN16931-R008). The preflight flags the missing date. When available, map the original invoice's actual supply date and validate with the recipient. The German cross-check also reports BR-DE-21 for the separate Factur-X identifier.
- KoSIT 1.6.3 with the XRechnung 3.0.2 configuration from the 2026-08-31 release accepted 12 synthetic CII invoices. The sample missing an actual supply date received the expected BR-DE-TMP-32 warning. The other 11 passed both the schema and Schematron checks without that warning.
- Mustangproject 2.27.0 with embedded veraPDF reported valid XML and PDF/A-3b for 12 synthetic hybrids. The German cross-check reports an informational BR-DE-21 on the EN 16931 identifier. Factur-X and XRechnung intentionally carry different guideline identifiers. The omitted supply date case also produced a warning for the empty delivery group.
- Variations covered zero-rated, exempt and reverse-charge supplies, mixed rates, paid card, cash, cheque, SEPA, ordinary transfer, clearing, missing service date and a four-page invoice. The final CLI sample was verified separately. Its single associated XML file matched the standalone export byte for byte.
- These results apply to the generated fixtures. They do not certify every possible layout, logo, tax configuration, country or receiving network. Verify actual merchant data with current recipient rules. No network transmission, real payments or customer emails were performed.

## Before merchant rollout

1. Confirm editor, publisher, printer and configuration permissions with separate real roles. Verify that restricted users cannot preview records outside their native permissions.
2. Check customer and guest behavior on the actual storefront theme. Test direct links, hidden orders, alternate websites, disabled products and any private catalog rules.
3. Reconcile one discounted order, one split invoice and one adjusted refund against Magento. Include bundles, custom options, mixed tax rates and installed total collectors. Confirm that each barcode scans at print size.
4. Send to a controlled test mailbox only. Inspect the PDF and any existing MIME attachments in synchronous and queued delivery. Check custom transports against Magento's Symfony message implementation.
5. Queue jobs from all five grids using real operator roles. Confirm automatic cron execution, cancellation, retry and private download under load. Check expired-link behavior, CSV scope, cron monitoring and database capacity.
6. Confirm encryption key recovery, authorized retention, invoice deletion and archive access before preserving originals. Restore a database and its matching keys in a private test environment.
7. Test representative long documents and the largest expected batch on the deployment hardware. Review font coverage and all merchant-provided wording. Validate any statutory invoice requirements separately.

Only the dedicated Factur-X output requests PDF/A-3b. Ordinary print files and merged batches are regular PDF documents. The optional signing utility operates on a separate copy outside Magento. The module does not submit invoices, execute arbitrary templates or import third-party document formats.
