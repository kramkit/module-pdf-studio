# KramKit PDF Studio

> [Guided demo](https://kramkit.com/extensions/pdf-studio/#demo) · [Screenshots](https://kramkit.com/extensions/pdf-studio/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/pdf-studio/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=pdf-studio)

## 1.0.1-rc.1 · Staging release

Catalog PDFs validate the same image data they render. Unreadable files, images over 5 MiB and images over 16 million pixels are skipped.

Test on a staging copy before production use. Use the normal Magento deployment process and clean the affected caches.

A Magento 2 module for designing, routing, printing and delivering sales and catalog documents. Build conditional layouts, check routing and issue local PDF, Factur-X and XRechnung exports from versioned profiles. It starts with every delivery channel off.

## Studio 1.0.0

The local compatibility checks cover Magento Open Source 2.4.8-p5 with PHP 8.4 and 2.4.9 with PHP 8.4 and 8.5. Review the [verification scope](docs/Verification.md) before enabling a delivery channel. Test each store with its own themes, roles, recipients and print destinations.

- Start with 25 collections, move sections, edit text on the page and check a live PDF using an authorized record or sample. Compare the current and proposed brand across linked profiles before publishing.
- Review risks in a rendered sample, preserve profile references in print jobs and use **PDF Document Center** to retrieve originals and investigate failures.
- Plan picks by source, zone, aisle and bin. Verify packing with a scanner, download Zebra stock labels or choose 58 and 80 mm receipt layouts.
- Build private paginated catalogs with quantity pricing, linked contents, QR links and comparison tables. Configure store-specific printing to CUPS, a local agent or PrintNode.
- Use optional structured invoice data, encrypted electronic originals, local validation and offline PDF signing. See the [integration guide](docs/Integrations.md) for opt-in KramKit connections.
- Give authenticated customers scoped REST and GraphQL access to enabled formats.

### Existing workflows

- Find a starting point in 11 workflow recipes and 12 standard document profiles. Adapt eight styles with a visual Canvas, editable stationery, installed brand fonts and a restricted HTML and CSS editor.
- Build a [product brochure](examples/catalog-brochure.json) with an indexed cover for short collections, local product images and separate product pages. Proof a sample inside the editor without saving the draft.
- Adjust column headings, widths and alignment. Sort quantities and prices numerically, use up to four footer blocks and separate documents in a duplex bundle.
- Choose transaction fields or public product attributes and position them alongside standard item columns. Include linked gift messages where appropriate. See the [tax example](examples/tax-invoice.json).
- Print complete order packets, separate related invoices, shipments and refunds, or an admin-only salable stock worksheet. Choose from 38 barcode options including variants and supplements.
- Try the [dispatch pack](examples/dispatch-pack.json) for a tracking code, detachable address labels and an appended return form. Use the [stock label profile](examples/stock-labels.json) for partially used sheets.
- Preserve the first issued ordinary invoice PDF in encrypted storage when enabled. Review the [original invoice instructions](docs/Handbook.md) before activating this option.

## Install from the module ZIP

Install and enable KramKit Core (`kramkit/module-core:^0.1`) and its dependencies first. Extract the archive into `app/code/KramKit/PdfStudio/`. The files `registration.php` and `composer.json` belong directly in that directory. Run the following in a development or staging Magento root and follow your usual deployment process.

```sh
composer require 'mpdf/mpdf:^8.3.2' 'mpdf/qrcode:^1.2.2' 'setasign/fpdi:^2.6.12' 'symfony/intl:^6.4 || ^7 || ^8'
bin/magento module:enable KramKit_PdfStudio
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f en_US
bin/magento cache:clean config layout block_html
bin/magento kramkit:pdf:check --store=default --published --readiness
bin/magento kramkit:pdf:invoice --format=facturx
```

Use the actual store code. Verify PHP cURL, BCMath, DOM, XMLWriter, ZIP, zlib, GD, mbstring, fileinfo and intl before installing. Deploy any additional active locales. File-copy installations must also satisfy the Magento, PHP and Symfony requirements in [composer.json](composer.json). The [MIT license](LICENSE) covers the KramKit module. Composer installs the PDF libraries separately. In the tested configuration, `mpdf/mpdf` uses GPL-2.0-only, `mpdf/qrcode` uses LGPL-2.1-or-later and `setasign/fpdi` uses MIT. Review the licenses and source distribution obligations of the versions you ship before redistributing a combined installation. For a Composer-managed installation, expose this directory as a package repository and require `kramkit/module-pdf-studio` instead of copying it into `app/code`.

When upgrading, back up the database and Magento encryption key, refresh the files and dependencies, apply the schema upgrade and regenerate Magento code and static assets. Upgrades from 0.6.0 add brand links, automatic print jobs, electronic originals and four nullable event fields. Review new role permissions, refresh generated code on all hosts and keep the earlier encryption key available. Confirm that KramKit Core, Magento CSP, GraphQL, Web API, Gift Message, Inventory API and Inventory Sales API are installed. Provide the inventory implementation and Symfony Process dependency required by the manifest. Keep the existing tables and deploy the same licensed brand fonts to every worker.

The batch and automatic printing workers run in the dedicated `kramkit_pdf_studio` cron group. Standard Magento cron includes this group. If the scheduler only starts specific groups, add this one to the schedule every minute. After the first successful cycle run `bin/magento kramkit:pdf:check --store=default --published --require-cron`. The command exits unsuccessfully if either scheduled worker lacks a success in the last 15 minutes. Running a CLI worker separately does not create a Magento cron record.

For upgrades from 0.3.0 or earlier, review any profiles that rely on a billing VAT ID or old attribute code. VAT IDs now have explicit display switches and only eligible storefront attributes can print. Confirm delivery settings and exercise the examples before rollout.

## First print

1. Open **Sales → Operations → KramKit PDF Studio**. Open **Design → Start from a recipe**. Choose a type and design, then choose **Live preview** or **Open PDF** with sample data.
2. Save a draft. Select a permitted record by document number, SKU or internal ID to compare the preview with an existing transaction. **Check routing** reports what publication would change.
3. Publish. Under **Stores → Configuration → Sales → KramKit PDF Studio**, choose the store view and enable document generation. Enable the individual delivery channels only after checking their output.
4. Print from a sales grid or record. To revert a design, load its previous revision and publish it again.

## Electronic invoices and credit notes

Under **Sales → Operations → KramKit PDF Studio**, choose Invoice and open **E-invoice previews**. **Check invoice data** reviews the fields and balances. Download the sample CII files and open the hybrid PDF. For real data, configure seller identity, enabled formats, payment mapping, buyer reference and zero-rate VAT treatment in the correct store view. Test a known invoice and validate the files with the receiving system before enabling email or customer downloads.

The adapters target EN 16931 Factur-X PDF/A-3b and XRechnung 3.0 CII commercial invoices and credit notes. The integration does not transmit to external networks. Review the supported invoice, currency and tax cases in the handbook.

For credit notes, select **Credit memo → Electronic credit memo previews**. Turn on **Enable electronic credit notes** only after validating a saved, refunded memo linked to its original invoice. Refund email and customer account delivery each need their own switch and an enabled format. Try `bin/magento kramkit:pdf:invoice --creditmemo-sample --format=xrechnung` without enabling any delivery channel.

## Background printing

Apply `setup:upgrade` when upgrading from a previous build. Keep Magento cron running. Grant **Queue and retrieve personal print jobs** alongside print and source-record permissions. Choose **Prepare Background Print Job** in a sales or product grid. Retrieve the ZIP in **Sales → Operations → PDF Document Center**. Set archive and event retention under **Background printing and export history**. Review the separate history permission before granting cross-operator access.

Read the [merchant handbook](docs/Handbook.md), [verification notes](docs/Verification.md), [delivery plan](docs/Delivery-plan.md) and [change log](CHANGELOG.md). Complete the store-specific rollout checks in the verification notes before production activation.
