# KramKit PDF Studio

> [Guided demo](https://kramkit.com/extensions/pdf-studio/#demo) · [Screenshots](https://kramkit.com/extensions/pdf-studio/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/pdf-studio/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=pdf-studio)

A Magento 2 module for designing, routing, printing and delivering sales and catalog documents. Build conditional layouts, check routing and issue local PDF, Factur-X and XRechnung exports from versioned profiles. It starts with every delivery channel off.

## Studio 0.6.0

- Find a starting point in 11 workflow recipes and 12 standard document profiles. Adapt eight styles with a visual Canvas, editable stationery, installed brand fonts and a restricted HTML and CSS editor.
- Build a [product brochure](examples/catalog-brochure.json) with an indexed cover for short collections, local product images and separate product pages. Proof a sample inside the editor without saving the draft.
- Adjust column headings, widths and alignment. Sort quantities and prices numerically, use up to four footer blocks and separate documents in a duplex bundle.
- Choose transaction fields or public product attributes and position them alongside standard item columns. Include linked gift messages where appropriate. See the [tax example](examples/tax-invoice.json).
- Print complete order packets, separate related invoices, shipments and refunds, or an admin-only salable stock worksheet. Choose from 38 barcode options including variants and supplements.
- Try the [dispatch pack](examples/dispatch-pack.json) for a tracking code, detachable address labels and an appended return form. Use the [stock label profile](examples/stock-labels.json) for partially used sheets.
- Preserve the first issued ordinary invoice PDF in encrypted storage when enabled. Review the [original invoice instructions](docs/Handbook.md) before activating this option.

## Install from the module ZIP

Extract the archive into `app/code/KramKit/PdfStudio/`. The files `registration.php` and `composer.json` belong directly in that directory. Run the following in a development or staging Magento root and follow your usual deployment process.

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

Use the actual store code. Verify PHP BCMath, DOM, XMLWriter, ZIP, zlib, GD, mbstring, fileinfo and intl before installing. Deploy any additional active locales. File-copy installations must also satisfy the Magento, PHP and Symfony requirements in [composer.json](composer.json). The [MIT license](LICENSE) covers the KramKit module. Composer installs the PDF libraries separately. In the tested configuration, `mpdf/mpdf` uses GPL-2.0-only, `mpdf/qrcode` uses LGPL-2.1-or-later and `setasign/fpdi` uses MIT. Review the licenses and source distribution obligations of the versions you ship before redistributing a combined installation. For a Composer-managed installation, expose this directory as a package repository and require `kramkit/module-pdf-studio` instead of copying it into `app/code`.

When upgrading, back up the database and Magento encryption key, refresh the files and dependencies, apply the schema upgrade and regenerate Magento code and static assets. This version adds the `kramkit_pdf_original` table. Confirm that Magento Gift Message and Inventory Sales API are available with an inventory implementation. Keep the existing tables and deploy the same licensed brand fonts to every worker.

The print worker now runs in the dedicated `kramkit_pdf_studio` cron group. Standard Magento cron includes this group. If the scheduler only starts specific groups, add this one to the schedule every minute. After the first successful cycle run `bin/magento kramkit:pdf:check --store=default --published --require-cron`. The command exits unsuccessfully when it cannot find a print cron success from the last 15 minutes. A separate CLI worker does not create that Magento cron record.

For upgrades from 0.3.0 or earlier, review any profiles that rely on a billing VAT ID or old attribute code. VAT IDs now have explicit display switches and only eligible storefront attributes can print. Confirm delivery settings and exercise the examples before rollout.

## First print

1. Open **Sales → Operations → KramKit PDF Studio**. Open **Design → Start from a recipe**. Choose a type and design, then choose **Render here** or **Open PDF** with sample data.
2. Save a draft. Use an authorized internal record ID to compare the preview with an existing transaction. **Check routing** reports what publication would change.
3. Publish. Under **Stores → Configuration → Sales → KramKit PDF Studio**, choose the store view and enable document generation. Enable the individual delivery channels only after checking their output.
4. Print from a sales grid or record. To revert a design, load its previous revision and publish it again.

## Electronic invoices and credit notes

Under **Sales → Operations → KramKit PDF Studio**, choose Invoice and open **E-invoice previews**. **Check invoice data** reviews the fields and balances. Download the sample CII files and open the hybrid PDF. For real data, configure seller identity, enabled formats, payment mapping, buyer reference and zero-rate VAT treatment in the correct store view. Test a known invoice and validate the files with the receiving system before enabling email or customer downloads.

The adapters target EN 16931 Factur-X PDF/A-3b and XRechnung 3.0 CII commercial invoices and credit notes. The integration does not transmit to external networks. Review the supported invoice, currency and tax cases in the handbook.

For credit notes, select **Credit memo → Electronic credit memo previews**. Turn on **Enable electronic credit notes** only after validating a saved, refunded memo linked to its original invoice. Refund email and customer account delivery each need their own switch and an enabled format. Try `bin/magento kramkit:pdf:invoice --creditmemo-sample --format=xrechnung` without enabling any delivery channel.

## Background printing

Apply `setup:upgrade` when upgrading from a previous build. Keep Magento cron running. Grant **Queue and retrieve personal print jobs** alongside print and source-record permissions. Choose **Prepare Background Print Job** in a sales or product grid. Retrieve the ZIP in **Sales → Operations → Print Jobs and History**. Set archive and event retention under **Background printing and export history**. Review the separate history permission before granting cross-operator access.

Read the [merchant handbook](docs/Handbook.md), [verification notes](docs/Verification.md), [delivery plan](docs/Delivery-plan.md) and [change log](CHANGELOG.md). Complete the store-specific rollout checks in the verification notes before production activation.
