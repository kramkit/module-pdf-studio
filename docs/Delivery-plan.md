# PDF Studio delivery plan

## Merchant outcomes and acceptance checks

1. **Design a document without code.** Start from a document recipe, pick a visual system, arrange columns, set page geometry and branding, then inspect a PDF using sample data or an authorized record. Check both paper orientations, long order lines, a multi-page order, international names and a narrow sheet.
2. **Publish safely across stores.** Keep revisions and the active edition separate. Select by document, store, customer group, country and payment with deterministic precedence. Check that editing a draft leaves live output unchanged, stale saves fail, and rollback creates a new revision.
3. **Run sales and fulfillment.** Print individual or batched documents for orders, invoices, shipments and refunds. Include pre-invoice and packing workflows, a price-free gift receipt, picking and returns. Check fractional quantities, split documents, product options, no double-counted composite items, private comments, canceled quantities and mixed stores.
4. **Deliver only to the intended reader.** Keep native replacement, account downloads and email attachments separately opt-in. Require the correct ACL and ownership. Exercise the disabled state, wrong customer, preview restrictions, message isolation, and failures without sending customer mail.
5. **Publish product information.** Prepare product sheets and compact catalogs from the product grid. Verify that only intended attributes and constrained media enter the document. Check the store used for prices and filtered selection.
6. **Release a reproducible build.** Verify schema, dependency resolution, source language, render output and the installable archive. Document what was actually tested and which paths need store-specific acceptance.

## Electronic invoice and editor milestone

- Verify copy, duplicate, move, undo and conditional visibility across saved profiles. Check escaped text, inaccessible fields, mobile widths and PDF output on representative stores.
- Reconcile persisted invoice lines, discounts and shipping before writing CII. Keep generated hybrid and XML data identical. Check the sample and negative cases against external validators and verify the installed preview endpoints.
- Keep electronic exports separate from ordinary delivery. Verify ACL, signed-in ownership, email fallback behavior and the per-file ZIP boundary before rollout.

## Refund and background printing milestone

- Reconcile refunded quantities, recorded discounts, tax and shipping against the referenced invoice. Verify original issue date, partial refunds, unsupported adjustments, ownership and delivery settings. Validate standalone and embedded XML with sample documents.
- Preview a branded cover and continuation heading. Exercise presets, undo, compact paper, a two-page warehouse manifest and a hybrid PDF with a decorated letterhead.
- Resolve selections in Magento, verify permissions and store formats, claim each job once, and publish complete archives only. Check cancellation, retries, stale workers, file recovery and removal.
- Keep print downloads private. Show operational events within their role scope, check CSV safety and verify that job and event retention are independent.

## Page design and warehouse label milestone

- Combine a two-page imported letterhead, page-specific marks and an HTML item table. Verify typography, repeated headings, options and page breaks in rendered output.
- Compare the editor totals, persisted refund taxes, selected item properties and ordinary PDFs. Preserve the reconciled presentation and matching structured data for hybrid files.
- Test partial sheets, overflows, alternative paper sizes and optical decoding. Test a maximum-size selection through a local worker.
- Save and restore artwork in a transaction. Confirm that invalid HTML and unsupported backgrounds are rejected, and check that reusing a brand leaves routing and content intact.

## Fulfillment and operating checks

- Reprint the original invoice after changing the template. Verify single-file identity, mixed-document assembly, store isolation and confirmed removal.
- Test permission combinations for related documents, order packets and website-specific stock. Restrict additional data to the selected attributes, approved extension fields and linked messages.
- Print long dispatch forms and check the reserved label area. Verify label and layer conflict recovery, positioned fields, code values, inserts and the separate hybrid invoice path.
- Confirm the print worker runs in its own cron group. Check the module schema, encryption round trip and recent worker activity before enabling delivery.

## Catalog and print workflow checks

- Compare the in-place sample with a full PDF. Change the draft and verify stale responses cannot replace a newer preview. Test the separate record permission.
- Print the same four sales documents in every style and orientation. Check narrow footer stacking, paired labels, item alignment and a two-sided bundle with mixed paper sizes.
- Verify storefront price removal after changing sort order and column widths. Confirm a cover and five separate product pages, description cleanup and rejection of mixed stores.
- Run schema, code compilation, static deployment, scheduler and document checks on isolated installations before repeating them against the merchant environment.

## Version 1.0.0 acceptance

The [verification scope](Verification.md) records clean installations, upgrades from 0.6.0, production builds, private document access, print processing and the six optional data integrations. The editor and Live Preview were also checked in Magento Admin with sample and authorized invoice data.

For each merchant deployment verify the nine tables, both scheduled workers, generated classes and en_US assets. Compare signed and unsigned copies with the actual recipient validators. Use a controlled mailbox and authorized print destinations. Verify the physical result, barcode scans, destination failure recovery and operator permissions. Test each enabled integration with the exact installed companion versions. Keep unverified channels disabled.
