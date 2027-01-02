# Change log

## 1.0.1-rc.1

Catalog PDFs validate the same image data they render. Unreadable files, images over 5 MiB and images over 16 million pixels are skipped.

Use the normal Magento deployment process and clean the affected caches. Verify this prerelease in staging.

## 1.0.0 — 2027-01-01

- Reworked the Studio workspace with a full-screen mode, live PDF proofs, inline editing, selectable data, draft autosave and layout checks. Added Canvas guides, zoom, multiple selection, session locks, groups and layer copy.
- Added 25 collections with rendered previews. Brand Kits link reviewed editions in one scope and stop on concurrent changes.
- Added PDF Document Center, edition and record metadata, reprinting, attachment-failure review and original downloads. New batch jobs pin published layout revisions and check ownership before release.
- Added opt-in store print rules, destination monitoring, a local print agent, thermal formats, Zebra stock labels, source-based picking and packing verification.
- Added item units, VAT treatments, buyer GLN, billing periods, payment allocations, independent encrypted electronic originals and optional offline signing and validation tools.
- Added private catalog volumes, indexed group and tier prices, linked contents, gallery, QR and comparison options, customer APIs and optional KramKit field providers.
- Fixed keyboard saves during inline editing, stale previews and revisions after switching drafts, and overlapping Brand Kit requests.
- Reject malformed automatic print rule lists. Treat an unverified PrintNode response as uncertain and allow the local agent to finish a handoff on shutdown. The strict readiness check now verifies both scheduled workers.
- Select the latest applied Order Editor change by approval time and count Shipment Tracking packages awaiting their first scan.
- Fixed guest account links returning a server error. Guest requests and malformed record IDs now return a missing page before any order lookup.
- Upgrade the schema, dependencies, generated classes and static assets. Test store settings, optional modules and print destinations before enabling them. See [verification](docs/Verification.md).

## 0.6.0 — Product brochures and print layout controls

- Added an illustrated brochure recipe and an importable catalog profile. Added cover indexing for small collections, separate product pages, scoped descriptions, larger local images and price-free public sheets.
- Added an on-demand embedded sample with cancellation, draft invalidation and a separate-window fallback. Added editable headings, width budgets and alignment for effective item columns, including additional attributes and tax columns.
- Added ascending and descending numeric and natural sorting, four footer blocks, billing and paired shipping labels, and optional blank reverse pages for duplex print bundles.
- Kept the standard Factur-X column definitions. Preserved existing mixed email parts without creating a nested mixed container. Removed a deprecated test-only GD call on PHP 8.5.
- Expanded editor, permission, delivery, catalog and print regression checks. Adjusted landscape spacing on the Atelier layout.

## 0.5.0 — Fulfillment, invoice originals and operational checks

- Added 10 searchable recipes and retained the 12 standard profile types. The editor can position selected fields among standard columns and insert approved placeholders into HTML rows.
- Added order and item gift messages, additional sales fields, deployment-defined aliases and the `kramkit_pdf_sales_fields` event. Expanded the built-in fonts to 13 and added support for deployment-managed brand fonts.
- Added four detachable label layouts, duplicate delivery address suppression, protected Canvas space and a control to move a conflicting layer. Normalized custom paper orientation to match the editor.
- Added static PDF inserts of up to ten pages, selectable document and item code values and 38 barcode choices. Corrected lowercase Full ASCII Code 39 encoding.
- Added related-document printing, order packets, an admin-only website stock worksheet and opt-in encrypted storage for ordinary invoice originals. Added private CLI export and confirmed purge.
- Added `--readiness` and `--require-cron` to the rendering check. Moved the worker to the `kramkit_pdf_studio` cron group. Sites that schedule explicit groups must add this group.
- Upgrades require the new original invoice table, updated dependencies, generated code and static assets. See the [installation steps](README.md).

## 0.4.0 — Page design, sales data and labels

- Added 24 positionable layers per profile, millimeter snapping, page rules, keyboard editing and fixed text, line, shape and barcode elements.
- Added revision-backed PDF backgrounds with first and continuation artwork. Copy brand settings from another saved revision and optionally replace the background and layers.
- Added a restricted HTML and print CSS editor with starting layouts, validated placeholders, repeated item rows and a layout check. Rendering escapes transaction values.
- Added a searchable field picker and regular PDF controls for tax-inclusive and tax-exclusive amounts, rate groups, VAT IDs and conditional tax notes. Billing VAT IDs now require an explicit switch. Ineligible attributes are omitted.
- Added eight barcode formats, label grids, starting slots and per-line copies. Label mode replaces the usual PDF for a matching profile. Verify every delivery channel before publishing.
- Added three importable examples, a transactional editor fixture, an optional 250-order queue test and checks for public product price removal and hybrid document isolation.
- Existing profiles receive defaults for new settings. No additional database tables are required for an upgrade from 0.3.0.

## 0.3.0 — Refunds, background printing and stationery

- Added CII credit notes with the original invoice reference, recorded refund, partial shipping, VAT breakdown and zero amount due. Credit memo previews, CLI samples, ZIP files, account links and email attachments share the same document checks.
- Added a print queue in five grids. Operators can check progress, cancel work, retry a failed run and collect an encrypted-at-rest ZIP before expiry. Magento cron or the worker command processes one queued job at a time per invocation.
- Added a filterable export history, role-scoped CSV downloads and separate retention settings for job files and event metadata.
- Added four stationery presets, first and continuation page previews, logo and letterhead controls, running headings and repeating footer treatments. Added refund and warehouse JSON examples.
- Existing profiles retain their defaults. Apply the database upgrade, refresh generated code and deploy the admin assets. Electronic credit notes start disabled.

## 0.2.0 — Electronic invoices and layout editor

- Added local CII generation for Factur-X and XRechnung, hybrid PDF/A-3b generation, independent electronic delivery settings, export permissions and one-invoice-per-file ZIP downloads.
- Added invoice preflight, exact amount reconciliation, VAT breakdowns, payment mapping, optional supply dates and explicit zero-rate handling. The adapters stop on unrecognized totals.
- Added an interactive paper preview, reorderable conditional sections, independent block copies, history shortcuts, density and heading treatments. Legacy profiles inherit the original reading order. Two JSON profiles demonstrate invoice and shipment workflows.
- Added a sample and record export command, a rollback-only database fixture and a repeatable external validation check. All electronic invoice channels start disabled.
- CLI rendering now uses the storefront area so parent theme translations also load when the translation cache is empty.

## 0.1.0 — Staging build

- Added a visual workspace for twelve document types with eight print designs, live layout feedback, sample and record previews, and a rule simulator.
- Added revision history, conflict detection, independent publication, rollback and portable JSON profiles.
- Added admin printing, mixed-layout batches, order allocation lists, optional native print replacement, signed-in customer downloads, product sheets and separate sales and terms attachments.
- Added a sample rendering command, automated tests and a transactional Magento verification script.
