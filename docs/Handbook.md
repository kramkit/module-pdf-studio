# KramKit PDF Studio 1.0.0

## Start with one store

The design workspace is available under **Sales → Operations → KramKit PDF Studio**. Start with one invoice, one store view and a test customer group. Keep delivery off while editing. The editor works with sample data even before the store can print.

The controls change the working copy. The page illustration shows the base design. **Open PDF** generates a real file from the unsaved settings. Use it to check pagination, artwork, positioned layers, custom fields, tax, label alignment and barcodes.

| Task | Where to go | What to check |
| --- | --- | --- |
| Inspect a draft in place | Sample data → Live preview | Check that the PDF refreshes after editing. |
| Test a design | Sample data → Open PDF | Read the entire file and inspect the paper size. |
| Verify a real order | Specific record → Find records | Search by exact document number or SKU. Check the store and record type before choosing a match. |
| Predict a rule change | Specific record → Check routing | Compare the current winner with the winner after a hypothetical publication. No revision is written. |
| Keep work private | Save draft | Check the saved and published revision numbers separately. |
| Publish a revision | Publish | Review the scope and verify a matching and a nonmatching record. |
| Stop using a layout | Unpublish | The next matching rule or the built-in layout takes over. |
| Recover a design | Revision history | Load the earlier revision, inspect its PDF and publish a new revision. |

**Live preview** submits the working copy after a short pause in editing. The viewer discards obsolete responses. **Render here** makes a single proof. Use **Open PDF** when your browser blocks embedded PDFs. A real proof can contain personal data. Close the preview before sharing the screen. Switch on **Auto-save drafts** to save after an idle period. Review any conflict before saving again. Autosave never publishes.

Choose **Collections** to browse 25 sample invoice designs by family. The thumbnails show rendered examples. Apply one to the current type and review the actual document. Use **Full screen** for more space and Escape to return. Drag an editable section on the page or edit its text directly. In **Canvas**, use zoom, millimetre rulers, guides and multiple selection to align layers. Groups, locks and copied layers are editing aids for the current session. Save the resulting layout as a draft.

Try the relevant samples for long names, international text, 100 lines, business customers, discounts and partial documents. **Check layout** renders a sample and reports page dimensions, layout and data risks. Some checks estimate available space. Inspect the first and last pages, breaks, overlapping text and scan quality on the intended paper.

A record preview checks both the PDF printing permission and the Magento permission for the chosen entity. A preview uses the profile in the editor even when routing would select a different profile. Publication and channel activation are separate operations.

## Start from a recipe

Open **Design → Start from a recipe**. Search by document or task, for example “tax invoice”, “dispatch”, “SKU label” or “returns”. Choose a curated design or a standard document type. Studio opens a new unsaved draft and asks before discarding unsaved changes. Enter your profile name and store details, review **Open PDF**, then save or publish.

## Choose the document type

| Type | Input | Operational meaning |
| --- | --- | --- |
| Order confirmation | Order | Ordered quantities, original prices and persisted totals |
| Pro forma invoice | Order | A reference document before an invoice exists |
| Invoice | Invoice | Quantities and amounts from that invoice, including partial invoices |
| Packing slip | Shipment | Contents of the selected shipment and its tracking details |
| Credit memo | Credit memo | Refunded quantities, refund amounts and adjustments |
| Pre-shipment slip | Order | Physical quantities ordered less cancellations, including items already shipped |
| Picking list | Order | Physical quantities still to ship, excluding dummy rows |
| Gift receipt | Order | Products and quantities with optional Magento gift messages. Prices, addresses, payment, shipping, item options and order comments are hidden. |
| Return form | Order | Ordered lines with space for the reason and signature |
| Terms and conditions | Order | Merchant-provided text for an optional separate email attachment |
| Product sheet | Product | One product per sheet with its SKU and optional thumbnail |
| Product catalog | Selected products | A comparison table, label sheet or illustrated brochure |

Printing does not issue invoices, capture payment, change inventory or authorize returns. A return form lists ordered quantities and makes no decision about return eligibility. Use an actual shipment for an exact historical packing slip.

## Print a product brochure

Open **Design → Start from a recipe → Product brochure**, or import the [catalog example](../examples/catalog-brochure.json). In a product sheet or catalog profile, turn on **Use brochure layout**. Turn off label sheets and custom HTML first. Choose the cover, product images and short, full or no description. For a single public product, turn off the cover if the product should appear immediately.

The cover uses the brand, title, store identity and introduction. A short catalog of up to eight products also gets a numbered index when the printable page has at least 100 × 155 mm and the combined introduction, address and title fit 200 characters. By default each product starts on a new page. A catalog can target one to four products per page. Enable a linked contents page, product QR links, up to three additional images and a comparison of approved fields as needed. Lengthy content can continue onto another page. The brochure replaces the standard section sequence. It keeps the running heading, footer, watermark, Canvas, background and inserts.

Choose **Content → Item table** for SKU, price, barcode and product attribute selection. Use **Data & tax** for additional public product attributes. The product name remains the page heading. Public product sheets remove the standard price column and price sorting. Review free text, images and custom attributes separately before making them public.

The main local product image takes priority over the thumbnail. The renderer accepts local JPEG and PNG files up to 5 MiB and 16 megapixels and resamples brochure images to a maximum edge of 580 pixels. Short descriptions use up to 1,200 characters and full descriptions up to 4,000. HTML, scripts and store directives are removed. Check the actual store view with a product that has a long name and a missing image. Select up to 50 products in one store for a catalog.

### Generate large private catalogs

Publish a catalog brochure for an active store. Run `bin/magento kramkit:pdf:catalog:generate --store=default --output=spring-preview --volume-size=24`. Choose an unused directory name under `var/kramkit-pdf/catalog`. Keep the files private and remove obsolete runs. Volumes use 1–50 products in entity ID order, with sorting applied inside each volume. Use `--category` or a paired `--attribute` and `--value` to narrow the selection. Select filters expect option IDs.

Prices are omitted by default. For private simple-product offers, add both `--customer-group` and `--quantity`. Confirm the store price index, currency and tier basis. Shared catalogs and catalog permissions require separate integration. Keep these files out of public media directories.

## Design and branding

Choose a visual style from the gallery. **Folio** gives the heading a single accent line. **Ledger** uses a compact striped table. **Atelier** centers a serif heading. **Grid** frames the reference and rows. **Stripe** adds a strong upper band. **Mono** uses black, monospaced text. **Parcel** brings the warehouse reference forward. **Horizon** gives the title a full-width banner.

Set a brand name, business address and accent color. Blank brand and address fields use the store view name and the Magento PDF identity address. **Show logo** uses the store PDF logo in the sales identity settings. Use JPEG or PNG media on the local Magento media filesystem. Product images use the thumbnail attribute. Missing or unsupported images leave that space empty. Review narrow or tall logos on the real PDF.

Use **Paper and type** to select A4, A5, Letter, Legal or a custom sheet. Custom dimensions are whole millimeters from 80 to 500. Portrait uses the short edge as the width. Landscape uses the long edge. Allow at least 60 mm in both directions after margins. Set the margin between 6 and 30 mm and body size between 8 and 13 points. With the default font selected, Mono uses a monospaced face and Atelier uses a serif face. Test right-to-left layouts with the exact scripts and fonts used in the store.

### Select a brand font

Ask your deployment team to install licensed TrueType files under `app/etc/kramkit_pdf/fonts/` in every environment that renders the profile. Use a regular file such as `brandatlas.ttf` and optional variants `brandatlas-B.ttf`, `brandatlas-I.ttf` and `brandatlas-BI.ttf`. Each file can be up to 8 MiB. Select the family under **Design → Paper and type → Font** and check its glyphs in the generated PDF. Profile JSON carries the family key. Install the same files on the destination before importing or choose a built-in font.

### Build stationery

Open **Stationery**. **Classic frame** centers the heading inside a frame. **Modern band** pairs a top band with a tinted letterhead. **Bold block** puts the reference first on a solid background. **Minimal rail** adds a slim side edge. Each preset starts from the stationery defaults. Use Undo to restore the previous settings or **Reset stationery** to return to the base layout.

1. Choose the top band, bottom band, frame or side rail. A thickness of 0 uses the automatic width. Choose 1–6 mm for a fixed edge. Leave the stationery color linked to the document accent or give it its own color.
2. Arrange the identity and document number, choose a white, tinted or solid background, set 0–8 mm of inset and adjust the divider. Solid fills choose a contrasting text color.
3. Place the store logo above or below the brand or on its own row. Set the maximum width from 12 to 52 mm. The print layout fits the logo to the available space.
4. Switch between **First page** and **Continuation**. Add the document title or brand and number to subsequent pages. Set the repeating footer alignment and treatment. Always open the actual PDF with a long order before publishing. The continuation preview illustrates a page style and does not calculate the number of printed pages.

Expand **Additional footer blocks** under **Running pages** for up to four text blocks in total. Each block accepts 180 characters and document placeholders. Empty blocks take no space. The PDF divides the row equally when each block has at least 36 mm of available width. On narrower pages it stacks them. Long expanded text may end in an ellipsis. Use the actual PDF to verify important values, including the page number on a separate row.

### Update a Brand Kit

Save a source and publish recipient profiles in the same store scope. Open **Brand Kits**, select the source revision and up to 20 recipients. Backgrounds and Canvas layers are separate choices. Select **Review changes**, inspect the before and after proofs, then confirm publication with a publisher role. The operation creates linked editions together. A pending draft or stale revision stops the batch. Repeat the review to propagate a later change. A saved link never silently republishes recipient profiles.

### Copy a brand across documents

After saving a profile, open **Stationery → Reuse a saved brand** in a second profile. Choose the source revision. **Copy brand** transfers the business name and address, logo settings, accent, font, header and footer. Select **Replace background** or **Replace Canvas layers** only if you want to overwrite those parts of the destination. An empty source clears the selected part. The paper size, routing and sales content stay with the destination.

The copy is independent. Check positions on the destination paper and verify the address for the target store. Use **Undo** to roll back the copy before saving.

### Use a PDF letterhead as the background

In **Stationery → PDF background**, choose a flat, unencrypted PDF with one or two pages, up to 512 KiB. Export as PDF 1.4 with a standard cross-reference table if the file is rejected. Flatten linked, interactive or fillable artwork before upload. The artwork is stored with the profile revision and included in exported profile JSON. A profile JSON file can be up to 2,000,000 bytes.

Apply page one to all pages, the first page only or continuation pages only. With a two-page file, use page one on the first page and repeat page two on the rest. **Fit and center** preserves proportions. **Fill the entire page** stretches the background to the document size. Use **Keep file without printing** to suspend it or **Remove background** to clear it from the working copy. Check registration against the page margins in **Open PDF**.

### Add a cover or supplementary pages

In **Stationery → PDF inserts**, choose a self-contained, unencrypted PDF of 1–10 pages, up to 512 KiB. Set **Insert position** to **Before the document** or **After the document**. Studio imports the visible pages as static artwork at their original sizes and keeps the ordinary document’s page numbering. The insert travels with the revision and exported JSON. Use **Remove PDF insert** to clear it from the draft. Upload a flattened PDF 1.4 if the source contains links, forms or attachments or exceeds the supported complexity.

### Add detachable labels

In **Stationery → Detachable labels**, choose a shipping address with optional return address, a return address and reference, a packing reference with delivery address, or a document reference. Choose the first, last or every page. For return labels, enter the merchant’s postal address in up to seven lines and 400 characters. Enable **Show delivery address** to print the recipient. **Hide duplicate delivery address in the document body** hides a repeated postal address when billing is displayed and matches.

Choose **Billing address** to print only the billing label, including on virtual orders. Choose **Shipping and billing addresses** for two distinct labels on physical orders. Enable the corresponding address switches under **Content → Addresses and methods**. To print a gift note next to a shipping label, enable **Include order and item gift messages** in Design, then choose **Shipping address and order gift message** on orders or packing slips. The label uses the order-level note. An absent note leaves a single shipping label. Check long messages at actual print size.

Canvas marks the reserved area at the bottom of the sheet. A conflict links to the affected layer. Select **Move above labels** to reposition it when there is space. Check the new position against the rest of the design. Inspect the cut lines in a representative **Open PDF** preview. Shipping labels require a physical order. Item label sheets and Factur-X use their own output.

### Position elements on the Canvas

Use **Canvas** for elements that need a physical position. Add text, a variable, line, outline, fill, Code 128 or QR code. Drag an element to move it and use the corner handle to resize it. The inspector measures from the top left of the sheet in millimeters. The arrow keys move the selected element by 1 mm, Shift moves it by 5 mm, and Alt with the arrow keys resizes it. **Snap to 1 mm** applies while dragging.

Use the layer list to change the stacking order, duplicate, hide or remove elements. A profile holds up to 24 layers. Assign a layer to every page, the first page, page two and later, or the last page. Canvas text accepts the document number, order number, date, store, currency and type tokens, plus `{{page}}` and `{{pages}}`. Fixed elements print over the document without moving the table. Check a multi-page PDF for overlaps, readable codes and the correct final-page placement.

### Arrange the table

Use the arrow buttons or drag a row. A table must keep Product or SKU. Product options appear under Product. Adding many columns on narrow paper may shrink the text. Remove optional columns or switch to landscape.

Expand **Column headings, widths and alignment** in the item table. Leave a field blank for the default heading or automatic width. Use whole percentages. If every column has a width, they must add up to 100. Otherwise leave at least one percent for each automatic column. Check the table again after changing the tax display or adding a field. Custom HTML rows have their own layout. Factur-X keeps the standard accounting table.

Choose **Item sorting** and **Sort direction**. Text fields use natural ordering. Quantity, price, tax, discount and line amount choices depend on the document type. Numeric sorting uses recorded values before currency formatting. Equal values retain their order and missing values come last.

| Need | Choose |
| --- | --- |
| Show the gross amount | Unit incl. tax and Total incl. tax |
| Distinguish discounts | Discount alongside the stored row amount |
| Explain tax | Tax amount, tax rate and a clear choice of unit price |
| Help the picker | Check, SKU, Product, Qty, Image or SKU code |
| Add one catalog property | Attribute and its storefront-visible Magento attribute code |
| Sort for the warehouse | SKU, name, attribute or quantity |

Sales item columns show the stored transaction fields. Row amounts can precede discounts. Consult the document totals for the final amount. Invoice and refund totals use Magento PDF total models. Check third-party adjustments against known transactions before rollout. Admin catalog prices are regular base-currency list prices for simple, individually priced products. Composite items with no single reliable price have a blank price. Public product sheets remove the price column. A custom item row that requires the hidden price falls back to the standard price-free table on a public link.

### Select fields and explain tax

Open **Data & tax**. Search by label or Magento attribute code, choose a field and select **Add attribute**. A profile can hold up to 20 fields. Set a label override and use **Move up** or **Move down** to set their order. Choose **Separate item column** for an eligible product or order item field. **Column position** lets you place it before a standard column or at the end. Multiple fields before the same column follow the list order. Removing the target column moves those fields to the end. **Below the item name** prints the field under Product, or under SKU if Product is hidden. Document, order, shipping and customer fields can appear with details or totals where available.

Product fields use storefront-visible Magento attributes and store-view option labels. On a sales document they reflect the current catalog. The transaction fields still come from the saved sales record. Missing values are omitted. Gift receipts and public product sheets limit the extra fields to eligible product attributes. Payment data, customer contact fields and internal product attributes are outside the picker.

For regular order confirmations, pro forma invoices, invoices and credit memos, choose prices and subtotals with tax, without tax or both. **Use document columns and Magento totals** follows the regular document controls. **Show recorded tax by rate when available** uses the saved amounts where the rates and total can be reconciled. Otherwise the PDF shows the recorded tax total. These options format stored amounts. The grand total follows the Magento record.

Enable the seller VAT ID to read it from store information. Enable the customer VAT ID to read it from the saved order. Both are optional. A tax note can appear always, when tax was charged or when the record shows no tax. Use a short note of up to 500 characters and verify the result with a representative transaction.

### Connect approved order and item fields

For supported companion modules see [KramKit module integrations](Integrations.md).

In a deployment module, configure the `orderFields` and `itemFields` constructor arguments of `KramKit\PdfStudio\Model\Data\Connections` as alias-to-label maps. For example, register `warehouse_reference` with the label “Warehouse reference”. An alias can read the corresponding record value or receive its value from a listener on `kramkit_pdf_sales_fields`. The listener can use the provided source, record and document to populate the selected aliases in the `values` object.

In **Data & tax**, select **Connected order fields** or **Connected item fields** on an order confirmation, pro forma invoice, invoice or credit memo. Place order fields with details or totals. Place item fields below the item name or in a separate column. Choose aliases in the deployment and expose only values approved for the document’s recipients. Recreate the same mappings on other environments when moving profiles.

### Print Magento gift messages

Under **Design → Output**, enable **Include order and item gift messages** on a gift receipt, order confirmation, pre-shipment slip or packing slip. The linked order message appears in the introduction. Linked item messages appear under the printed Product or SKU, with the sender and recipient when present. The option starts off. For a shipment, check that the preview includes the items being shipped. Use the channel settings and profile scope to control who receives the document.

### Text fields

The standard text fields accept plain text and preserve line breaks. Use the separate **HTML / CSS** tab to arrange a custom print layout. Insert a token in a text field by typing its full name with both pairs of braces.

| Token | Printed value |
| --- | --- |
| `{{number}}` | Document number, product SKU or catalog reference |
| `{{order_number}}` | Related order number for a sales document |
| `{{type}}` | Document type code |
| `{{date}}` | Display date, with an ISO date in the filename |
| `{{store}}` | Store view name, with the store code in the filename |
| `{{customer_name}}` | Order customer name, text fields only |
| `{{currency}}` | Currency code, text fields only |

A filename such as `{{type}}-{{store}}-{{number}}` receives a PDF extension automatically. Characters outside letters A–Z, digits, hyphens and underscores are normalized. Avoid placing private data in filenames or public product text.

### Print barcodes and SKU labels

In **Design → Output**, choose the **Document barcode** format. The 38 choices include checksum variants, code sets, retail supplements and postal marks. Invoices, credit memos and packing slips from a shipment also offer **Document code value**. Choose the document number or related order number, or choose **First tracking number** on a shipment. A missing tracking number leaves the mark empty.

Set **Item barcode** and add the **SKU code** column in **Content**. **Item code value** chooses the SKU or an eligible storefront-visible **Product attribute code**, such as a GTIN your catalog already stores. An empty attribute leaves the mark empty. Item label sheets use the same value source and their own **Label barcode** format.

| Format | Value to use |
| --- | --- |
| Code 128 | The default set B takes up to 32 printable ASCII characters. Set A takes up to 32 characters from space through underscore. Set C takes 2–32 digits in pairs. |
| GS1-128 | One application identifier and its value. Use `(01)` with a 14-digit GTIN or `(00)` with an 18-digit SSCC, including its check digit. The parentheses are optional. |
| Code 39 or Code 93 | Up to 20 uppercase letters, digits or supported punctuation. Code 39 Full ASCII accepts up to 12 printable ASCII characters. Code 39 offers checksum variants. |
| Interleaved 2 of 5 | Use 2–24 digits in pairs. For checksum variants, supply an odd 1–23 digits so the added digit completes the pair. Both offer bearer-bar variants. |
| EAN-13, EAN-8 or UPC-A | Exactly 13, 8 or 12 digits respectively, including a valid check digit |
| UPC-E | Eight digits, starting with 0 and ending with the valid check digit for the expanded UPC-A value. Enter the canonical compact form. |
| ISBN or ISSN | Enter a valid ISBN-10 or ISBN-13 with or without hyphens, or an ISSN with or without its hyphen. An eight-character ISSN uses publication variant `00`. Enter a valid 13-digit GTIN beginning with `977` to use another variant. |
| Retail add-ons | Enter the main code, a space and the exact add-on length. EAN-13, UPC-A, UPC-E and ISSN offer 2- and 5-digit add-ons. ISBN offers a 5-digit add-on. |
| Codabar | Start and finish with an uppercase A–D and enter 1–18 digits or punctuation from `-$:/.+` between them. |
| Code 11 or MSI | Up to 20 digits. Code 11 also accepts hyphens. MSI with Mod 11 adds a single checksum digit when the result is 0–9. |
| KIX or Royal Mail 4-state | KIX uses the Dutch postcode and house number, with `X` before an optional suffix. Royal Mail uses the UK postcode and two-character delivery point suffix. Enter both as uppercase without spaces. |
| USPS Intelligent Mail | Enter the 20-digit tracking code. Add a hyphen and 5, 9 or 11 routing digits when supplied. |
| USPS POSTNET or PLANET | Legacy formats. Enter 5, 9 or 11 digits for POSTNET or 11 or 13 for PLANET. The renderer adds the checksum. |
| QR | Up to 160 UTF-8 bytes |

The document, column and label controls use QR when a value does not fit the selected linear format. A single zero, a value over 160 bytes or a value containing control characters displays as text. Canvas has its own Code 128 and QR layers. Its Code 128 limit is 64 printable ASCII characters and an invalid expanded value leaves the layer empty. Print at actual size and test the scanner with real values.

Use **Labels** on a product sheet, catalog, order confirmation, picking list, pre-shipment slip or packing slip. **Print item labels on a sheet** replaces the regular output for that profile. Check every channel that uses it, including customer downloads and email attachments. Use a catalog profile for a dedicated stock-label run. Each label prints the product name, SKU and selected barcode, plus the line quantity when present. **Copies per item** counts copies of each item line, regardless of its quantity.

| Preset | Rows and columns | Label size |
| --- | --- | --- |
| A4 · 14 labels | 7 rows × 2 columns | 95 × 37 mm |
| A4 · 24 labels | 8 rows × 3 columns | 63 × 33 mm |
| 100 × 150 mm · single | 1 row × 1 column | 96 × 146 mm on 100 × 150 mm stock |

Use whole millimeters to match your stock. The grid allows 1–20 rows and 1–10 columns, with widths of 35–250 mm and heights of 20–200 mm. Set edge margins from 0 to 100 mm and gaps from 0 to 50 mm. The grid, gaps and margins must fit the paper. Choose the first unused slot to finish a partly used sheet. Slots run left to right, then top to bottom. Use up to 50 copies per item, with a run limit of 500 labels and 100 sheets. Check the actual PDF on plain paper at 100% scale before using label stock.

### Customize the flow with HTML and CSS

Open **HTML / CSS** and choose **Standard flow**, **Reference band** or, for documents with items, **Item rows**. Enable **Use custom HTML and CSS** to print your source. **Check layout** validates the fragment. Use **Open PDF** to see how it prints. Disabling the switch returns to the regular layout and keeps your source in the profile.

To add a reference strip above the standard flow, enter this fragment in **HTML layout**.

```html
{{letterhead}}
{{barcode}}
<p class="reference">{{store}} &amp; document {{number}}</p>
{{content}}
```

In **Print CSS**, style the strip with a simple class selector.

```css
.reference { color: #145451; padding: 2mm; text-align: right; }
```

Use `{{content}}` once for the complete flow, or place individual sections once each. Keep `{{body}}` on terms, and keep `{{items}}` or one `<tr repeat="items">` on documents with items. Include `{{totals}}` if totals are enabled and you place the sections individually. Repeating rows require a product name or SKU token. Use tokens for the selected columns and item fields, such as `{{item.field.product.material}}` for a selected material attribute. The position is always available as `{{item.position}}`. The options token `{{item.options}}` is available on documents that display item options. If you change the selected columns or tax display, check the tokens in existing rows.

For a simple item table, enable Product, SKU and Qty and try this fragment on a packing slip.

```html
{{letterhead}}
{{details}}
<table width="100%">
  <thead><tr><th>SKU</th><th>Product</th><th>Qty</th></tr></thead>
  <tbody>
    <tr repeat="items">
      <td>{{item.sku}}</td><td>{{item.name}}</td><td>{{item.qty}}</td>
    </tr>
  </tbody>
</table>
{{body}}
```

Use closed tags, quoted attributes and `&amp;` for a literal ampersand. Supported source includes headings, paragraphs, tables, lists and simple element, class and descendant selectors. The limits are 24,000 UTF-8 bytes of HTML, 12,000 bytes of CSS and 60 rules. Scripts, PHP, external resources and CSS page rules are blocked. The regular PDF markup and row limits still apply.

## Build a reusable document

Open **Profiles → Import profile JSON** to try an example from the module archive. Import opens an unsaved draft. Replace the sample identity, inspect the PDF and restrict its scope before publishing.

| Example | What to try |
| --- | --- |
| [Itemized invoice](../examples/itemized-invoice.json) | VAT callout and approval line |
| [Delivery confirmation](../examples/delivery-confirmation.json) | Shipment checklist and tracking note |
| [Refund statement](../examples/refund-statement.json) | Credit memo with a colored letterhead |
| [Warehouse dispatch](../examples/warehouse-dispatch.json) | Dispatch manifest with continuation heading and check column |
| [Branded dispatch](../examples/branded-dispatch.json) | Branded packing slip for a shipment |
| [Tax invoice](../examples/tax-invoice.json) | Invoice with explicit tax display |
| [Dispatch pack](../examples/dispatch-pack.json) | Position the weight column, check the tracking barcode and detach both address labels. The second page is a return form. |
| [Stock labels](../examples/stock-labels.json) | Stock label sheets |

**Design** controls the page, identity and file. **Stationery** controls letterhead, background, running pages, inserts and detachable labels. **Canvas** adds fixed elements. **Content** controls reading order, columns, conditions and text. **Routing** selects the published revision to use and **Profiles** holds the import, export and revision tools. Changing a draft leaves the active document alone until you publish.

1. Choose **Invoice**. In Design, select a theme and choose a frame, rail or band for the heading. Set the table density to compact, regular or airy. Density controls cell padding. It does not change order quantities or the font size.
2. Select a region on the preview page to edit it. In Content, choose **Callout** and **Add block**. Enter a heading such as “Tax information” and write “Keep invoice {{number}} with your order records.” Select **Has tax**. The block appears only when the document carries tax.
3. Move the block with its grip or the arrow controls. Try **Show hidden sections** to locate conditional content that the sample does not trigger. Open the generated PDF to check the actual page breaks. The item table and totals sections cannot be made conditional.
4. Save the draft. In another profile, expand **Copy from a saved profile**, select the callout and choose **Insert copy**. Use **Duplicate block** for variations within one profile. Copies are independent. Changing a source block leaves every copy unchanged.
5. Check the real record and publish after review. Undo and redo retain up to 50 editing steps during the current session. Use Ctrl or Command with Z to undo, Shift with the same shortcut to redo, and Ctrl or Command with S to save a draft. Consecutive edits in a text field are grouped into a single step.

The limit is 24 sections including the built-in ones. Use Text for instructions, Callout for an emphasized note, Divider for separation and Signature for a printed signature line. A signature line is a visual aid. It does not sign a file electronically. Delivery instructions and approval signatures are editable starting points.

Choose Always, presence or absence of a displayed delivery address, tracking, customer-visible notes, discount, tax, one line or multiple lines. Hidden delivery, tracking and note fields do not activate their corresponding conditions. Gift receipts and terms suppress the customer name placeholder. A price-free document cannot expose VAT or discount flags. Text is escaped even when imported from JSON.

## Electronic invoices and credit notes

Use **Invoice → E-invoice previews** to try every format with sample data. The example uses fictional parties and a document number beginning with DEMO. Do not pay, submit or route sample invoices.

| Output | Use | File contents |
| --- | --- | --- |
| Factur-X PDF | Send a readable document with its structured data | PDF/A-3b with one associated file named `factur-x.xml` and the EN 16931 profile |
| Factur-X XML | Inspect or integrate the structured version | The same CII data as the associated file for the same source and settings |
| XRechnung XML | Supply a recipient requesting the German specification | CII with the XRechnung 3.0 identifier, buyer reference, electronic addresses and payment details |

### Prepare the store

Open **Stores → Configuration → Sales → KramKit PDF Studio → Electronic invoices**. Choose the correct store view. Fill in the legal seller name and address, VAT ID with country prefix, contact name, email and phone. Enter the IBAN for transfer payments. The module checks the IBAN format and check digits. Verify account ownership independently.

- Select **Enabled electronic invoice formats** and enable document generation under Document delivery. Grant the operator **Generate documents**, **Export electronic invoices and credit notes** and native invoice access. Designing the profile also requires the editor permission. The account and email channels remain separate opt-ins.
- Map each Magento payment method explicitly. For example, enter `banktransfer=30,checkmo=20`. Unmapped methods stop export. Use 10 for cash, 20 for cheque, 30 for credit transfer, 48 for payment card, 58 for EUR SEPA credit transfer and 97 for clearing between partners. For cards, only the four digits from `cc_last_4` are used. Missing or malformed last-four data blocks the file.
- Set the payment term in days for open invoices. The default is 30. The invoice issue date uses the original store time zone. Paid invoices show the full prepaid amount and zero due. The module never captures payments or creates Magento invoices.
- For XRechnung, confirm that **Buyer reference (BT-10)** matches the reference required by the recipient. The default reads the payment purchase order number. Use an existing allowed order field for a routing identifier such as a Leitweg-ID. The module never substitutes its own order number. Electronic addresses use email scheme EM by default. Structured buyer data can supply a GLN instead.
- The optional **Supply date field (BT-72)** reads an actual ISO date from invoice data. If you enter a field code, all affected invoices must have a valid date there. Leaving it blank omits the date, which some recipients flag. Verify how the date is populated for split deliveries.
- Keep **VAT treatment of zero-rate lines** at **Stop and review** until the correct treatment is known. Z is zero-rated, E is exempt and AE is reverse charge. E and AE require the exemption reason. AE also needs the buyer VAT ID. The default setting covers zero-rate lines and shipping unless explicit item evidence applies. Do not use a single setting for mixed treatments.

### Supply explicit invoice data

Enable **Use structured invoice and order item fields** only when a trusted integration populates the following Magento data. The module reads values supplied at render time. It does not create ERP fields or infer them from product text.

- Set `kkpdf_unit` on each priced sales order item. Supported codes are C62, H87, KGM, GRM, LTR, MLT, MTR, MTK, MTQ, HUR, DAY, MON and ANN.
- For untaxed items provide `kkpdf_vat_category` as Z, E or AE and the required `kkpdf_vat_reason`. Use a consistent reason per category and rate. Check shipping separately.
- Set both `kkpdf_period_start` and `kkpdf_period_end` to ISO calendar dates when billing a service period. An optional `kkpdf_buyer_gln` is a 13-digit string with a valid check digit, emitted under scheme 0088. Credit notes use their original invoice for these fields.
- Use `kkpdf_prepaid` only for the exact amount allocated to this invoice, in invoice currency and whole cents. The amount must agree with the paid state. A credit note follows refund rules.

When KramKit Peppol is installed, the electronic proof panel can open UBL preview and queue status for a permitted saved invoice or credit memo. The Peppol module controls its own eligibility, permissions and network configuration. A preview does not submit a document.

### Review before delivery

Choose **Specific record** and enter the Magento invoice entity ID. **Check invoice data** compares line amounts, shipping, discounts and VAT to the persisted totals. It shows net, VAT, total, paid, due, the VAT groups, missing fields and disabled formats. A local field check cannot predict acceptance by every recipient. Validate the generated file with the recipient's current rules before enabling automated delivery.

The Factur-X hybrid uses the matching invoice or credit memo profile for the visual theme, logo, page geometry, stationery and eligible text blocks. Seller and buyer identity, payment or refund status, original line order, net unit prices, VAT and totals come from the structured data. The hybrid supplies the required details and columns directly. A watermark becomes a repeated footer label.

PDF backgrounds and inserts, detachable labels, Canvas layers, custom fields, regular tax display, label sheets, gift messages and HTML / CSS layouts apply to ordinary PDFs. The hybrid uses the invoice or credit note number if a document mark is enabled. Review a Factur-X proof separately to check the hybrid presentation.

The adapter supports open and paid commercial invoices in two-decimal currencies, with a single VAT rate per line and default unit code C62. A shipping charge is its own line. Discounts and tax compensation enter the net line amount. A split invoice uses the invoiced quantities. The adapter rejects canceled invoices, unsupported deductions, compounded taxes, mismatched totals and irreconcilable rounding. Check the unit code and tax treatment against the actual goods. Partial settlement schedules, external clearance, electronic signatures and transmission networks are outside this adapter.

### Issue an electronic credit note

Use **Credit memo → Electronic credit memo previews → Check credit memo data**. The sample refunds one item with a net credit of EUR 24.00 and VAT of EUR 4.80. The total refund is EUR 28.80 and the amount due is zero. This export documents a recorded refund. It cannot initiate a payment or change order state.

1. Enable the required electronic formats and **Enable electronic credit notes** for the store. Grant the electronic export permission, print permission and native credit memo access.
2. Choose **Specific record** and enter the credit memo entity ID. Use a saved memo in Refunded state with an original invoice ID. The original must be open or paid, with matching order, store and currency. If a supply date field is configured, its value comes from that invoice.
3. Review the original invoice number and issue date, refunded quantities, net credit, shipping, discounts and VAT. The electronic file uses CII type 381, positive credited amounts and zero payable. The settled refund has no payment request or seller bank instructions. The hybrid follows the credit memo profile while retaining these required values.
4. Download the file on the credit memo page or select up to 20 memos in **Sales → Credit Memos** for a synchronous ZIP. Use a background job for larger selections.
5. Enable **Allow credit note downloads in customer accounts** or **Attach electronic credit notes to refund emails** only if required. Each switch also needs the corresponding invoice channel format. The ordinary PDF switches remain independent.

Partial item and shipping-only refunds are supported when their values can be reconciled. A canceled or unlinked memo, manual positive or negative adjustment, invalid original reference, unallocated discount or unsupported deduction stops electronic export. Review the transaction with the accounting team. Ordinary credit memo PDFs can still display adjustments. The export validates each saved refund against its original invoice and relies on Magento for cumulative refund limits.

### Download and automate

Open the invoice in Sales for individual exports. Select up to 20 invoices in the invoice grid for a ZIP. Every invoice keeps its own XML or hybrid PDF. A failed invoice prevents the whole archive from being delivered. Customer account links require a signed-in owner and a storefront-visible order.

An enabled Factur-X email attachment replaces the ordinary invoice PDF. XRechnung is independent and can accompany the ordinary invoice PDF. If electronic generation fails, Magento can still send the original message. Review the store log, fix the invoice data and deliver the missing file separately. Keep automatic delivery disabled when receipt of the file is a prerequisite for sending the message.

Use these CLI commands on a development installation. Omitting the invoice ID produces synthetic data. Omitting the output path generates the file in memory. An output path must be absolute, outside Magento and new. Choose a private directory. Checking a saved record without an output path tests the current rendering without issuing an original. Writing a real document can preserve or reuse an encrypted electronic original when enabled.

```sh
bin/magento kramkit:pdf:invoice --format=facturx
bin/magento kramkit:pdf:invoice --format=facturx_xml
bin/magento kramkit:pdf:invoice --format=xrechnung --invoice-id=42
bin/magento kramkit:pdf:invoice --creditmemo-sample --format=facturx
bin/magento kramkit:pdf:invoice --creditmemo-id=81 --format=xrechnung
```

## Route each edition

Only published revisions participate. A rule must match the type and every condition it specifies. Fields left at All, Any or blank impose no restriction. Sales conditions use the order store, saved customer group, delivery country or billing country when no delivery address exists, and the payment method code. Catalog layouts use the store view.

**Priority** accepts 0 to 999. Higher numbers win. At the same priority, the rule with more matching conditions wins. The oldest profile ID settles any remaining tie. A missing match uses the built-in layout, except that terms require an explicitly published matching profile with a nonempty body.

For example, leave a general invoice profile at priority 10. Set a business invoice to the Wholesale group at 30. Add a store-specific wholesale profile at 30. The final rule wins for that store and group because it is more specific. Test records on both sides of each condition before publishing.

The history retains the revision number, timestamp, administrator and action. If another editor saved first, export your changes, reload and reconcile the revisions. JSON export carries profile settings and revision artwork. Import starts a new unsaved profile. Review the numeric store and group IDs when moving between installations.

## Turn on delivery

Open **Stores → Configuration → Sales → KramKit PDF Studio** and choose the correct configuration scope. All delivery channels are off on installation.

| Control | Effect |
| --- | --- |
| Enable document generation | Permits admin printing for that store. |
| Replace Magento print layouts | Replaces the selected native invoice, shipment and credit memo PDFs. |
| Customer account downloads | Adds links to the order detail page for permitted document types. |
| Attach PDF to the matching sales email | Includes the selected document in the corresponding sales notification. |
| Include terms with these emails | Attaches the published terms independently of the sales document. |
| Offer a public product sheet | Adds a price-free product download on compatible product pages. |

Admin printing needs both the PDF print permission and the relevant Magento permission. Account downloads require a signed-in owner and a storefront-visible order status. Guest orders do not gain a public download URL. Public product downloads require the active store and website, enabled product status and catalog visibility. Leave them disabled for private catalogs until custom visibility restrictions have been tested. A theme that removes the standard product container may need its own placement.

Enable email only in a test mailbox environment first. Inspect the message content, previous attachments and each new PDF. Check asynchronous delivery under the normal Magento cron schedule. A missing terms profile skips that attachment. If a render fails, the module logs a warning and lets the message continue. Customer-visible comments are optional. Private order history stays outside the PDF.

### Preserve original invoice PDFs

For the intended store view, enable **Stores → Configuration → Sales → KramKit PDF Studio → Document originals → Preserve the first issued invoice PDF**. This optional setting stores the first ordinary PDF that PDF Studio issues for a saved invoice, up to 8 MiB, encrypted in the Magento database. Eligible single reprints return the original file. Combined PDFs assemble the preserved invoice pages with the other selected documents.

An eligible admin print, native print replacement, account download, ordinary email attachment or background render can issue the original. Studio previews and electronic formats use their own generation paths. Reprints keep the issued content after profile edits. With preservation disabled, ordinary renders use the current profile and stored originals remain available to the export command.

Originals stay until purged or until the corresponding invoice is deleted. Set access, backups and retention for the customer data they contain. Use the invoice entity ID and store view ID with these commands. Export requires a new file in an existing private directory. Purge permanently clears the stored bytes and blocks reissuance while preservation is enabled.

```sh
bin/magento kramkit:pdf:archive:export 42 1 /private/exports/invoice-42.pdf
bin/magento kramkit:pdf:archive:purge 42 1 --confirm
```

### Preserve electronic originals

Enable **Document originals → Preserve electronic invoices and credit notes** independently for each store after reviewing privacy, backups and retention. A successful issue retains encrypted bytes even when a later email or ZIP operation fails. Studio proofs skip issuance. Enabled channels reuse originals with the same store, entity type, entity ID and format. Turning off preservation resumes regular rendering. Archived material remains accessible for authorized export.

The first issued Factur-X PDF determines its embedded XML. A subsequent PDF must agree with an earlier standalone XML or the issue stops. Use `bin/magento kramkit:pdf:archive:electronic invoice 123 1 facturx /private/new-file.pdf` with actual identifiers and a new private path. For removal omit the path and supply both `--purge --confirm`. This permanently removes the Factur-X pair and leaves an issuance marker. XRechnung is independent. Plan explicit electronic archive cleanup, including after source deletion.

### Validate and sign a copy

For local checks install trusted validator releases on an isolated host. Set `KOSIT_JAR` and `KOSIT_CONFIG` to the validator and rules directory and `MUSTANG_JAR` to the Mustang CLI. Run `python3 tools/validate_invoice.py xrechnung invoice.xml`, `python3 tools/validate_invoice.py facturx invoice.pdf` or `python3 tools/validate_invoice.py facturx_xml facturx.xml`. Keep the host offline for confidential material. These wrappers expect the tested validator versions in the verification notes.

For an offline signed derivative, install `pyHanko==0.38.3` in a separate Python environment. Run `python tools/sign_pdf.py invoice.pdf signed.pdf --identity /private/identity.p12 --trust /private/roots.pem`. Keep the credential outside Magento with mode 0600. The tool prompts for its password, signs an unsigned file and validates a new copy against the supplied trust roots. It leaves the source and archive unchanged. Confirm recipient trust, revocation, timestamp and signature requirements separately. Revalidate the final hybrid file.

### Customer API

Use the authenticated customer’s store view. POST to `/rest/default/V1/kramkit/pdf/mine` with `{"type":"invoice","entityId":123,"format":"pdf"}`. The equivalent GraphQL operation is `mutation { kramkitDownloadDocument(type: INVOICE, entity_id: 123, format: PDF) }`. Decode the returned base64 string. Keep responses private. The file limit is 8 MiB before encoding. Supported types are order, invoice, shipment and creditmemo. Electronic invoice and credit memo formats are facturx, facturx_xml and xrechnung. Use uppercase enum values in GraphQL. Account settings, visible order status, owner and exact store scope apply.

## Print in batches

Select up to 50 records from one sales grid. The PDF Studio action combines the results, preserving per-document page geometry and numbering. For regular records the standard Magento action can fall back to the native layout for the whole batch. If a batch contains an invoice eligible for preserved native printing and the replacement cannot run, print the preserved invoices separately in groups of up to 50.

For two-sided printing, enable **Design → Output → Keep documents on separate sheets in two-sided PDF bundles**. When the preceding page is odd and either adjacent generated document requests separation, Studio inserts a blank reverse matching the previous page size. The final document gets no extra page. Each catalog is one document. Single downloads, individual files in ZIP jobs and preserved originals have no extra padding of their own. Enable duplex on the printer.

In the **Orders** grid, use **Print Order and Related Documents** to put each order before its invoices, packing slips and credit memos. Use **Print Invoices for Orders**, **Print Packing Slips for Orders** or **Print Credit Memos for Orders** to select only that related type. Each included record uses its own routing. The limit is 50 documents in the combined PDF after expanding the selected orders. Grant access to orders and the related types being printed. For more orders, queue **Order and related documents** to receive one PDF per order in a ZIP. Each packet still has a 50-document limit.

Use **Consolidate Picking List** for warehouse runs. The module separates stores and applicable layouts, combines identical SKU, product, variation and attribute values and prints each order allocation below the product. For example, two orders for 1.25 units each become one pick of 2.5 with both allocations. Empty runs produce an explanatory message. Check custom product options separately when they affect physical picking.

From **Catalog → Products**, set the Store View filter, choose products and select **Print Catalog** or **Print Product Sheets**. All Store Views uses the default storefront. Product catalogs are admin exports and may contain explicitly selected unpublished records. Review them before sharing.

### Print a warehouse stock worksheet

In **Catalog → Products**, choose the Store View for the warehouse’s website, select 1–50 products assigned to it and choose **Print Warehouse Stock Worksheet**. The operator needs **Generate documents**, product access and stock permission. The fixed worksheet lists each SKU, barcode, product name and salable quantity for the website’s assigned stock, sorted by SKU. Salable quantity accounts for reservations and the out-of-stock threshold. `N/A` indicates an unavailable salable quantity for the product type.

### Verify warehouse picks

Open **Sales → Operations → Warehouse Picking**. Choose an active source for the store website, enter up to 25 exact order numbers and select approved zone, aisle, bin and barcode fields. Build the pick list and review on-hand quantities and shortages. Older orders receive available units first. Print the combined PDF and scan the allocated items while packing. The check does not reserve stock, save a shipment or change orders.

### Receipt and label printers

Choose **58 mm receipt** or **80 mm receipt** and use compact receipt columns. Each portrait page is 200 mm long. Use at most three or four item columns respectively. The Factur-X presentation falls back to A4. On the Products grid choose **Download Zebra ZPL Stock Labels** for a local 50 × 30 mm file at 203 dpi. Test the stock, QR size and character set on the actual device before a print run.

## Automatic printing

Set a store view under **Automatic printing** and review a JSON rule array before enabling the switch. For example, `[{"event":"order_created","group":"*","document":"packing","transport":"cups","printer":"warehouse"}]` targets a local CUPS queue. Use a numeric customer group ID or the wildcard. Order creation supports order, proforma, packing, pick and gift. For invoice_created, shipment_created and creditmemo_created use the matching document type. The limit is twelve rules.

- For CUPS deploy `/usr/bin/lp` and configure the local queue. For PrintNode use transport `printnode`, a string printer ID and the encrypted store API key. PrintNode transfers the PDF to an external service. Obtain approval for customer data before enabling it.
- For `agent` use a private Unix socket. Create `/var/run/kramkit-pdf` with mode 0700 owned by the worker account. Run `python3 tools/print_agent.py --printer warehouse` as that account. Repeat the printer flag for other allowed local queues. Supervise this process and remove a stale socket only after verifying that no listener owns it.
- Review `bin/magento kramkit:pdf:print:status` or the destination panel in **PDF Document Center** with the separate monitoring permission. Cron handles one eligible job per worker invocation. `bin/magento kramkit:pdf:print:work` can send a real file. Submitted means the destination acknowledged it. Verify physical delivery separately. Check uncertain handoffs with the operator. Only confirmed failures support **Queue again** or `--retry=ID`. Disabling the matching rule stops future eligible work.

## Background print jobs

Grant **Queue and retrieve personal print jobs**, **Generate documents** and permission for the Magento source grid. Electronic runs also require **Export electronic invoices and credit notes**. Store settings and permissions are checked again during processing. The download checks the requesting operator, permissions and current format settings.

1. Select 1–250 records in Orders, Invoices, Credit Memos, Shipments or Products. In **Actions**, choose **Prepare Background Print Job**. Narrow a large filtered selection before submitting.
2. Choose a document and format. The list includes electronic options enabled for all selected store views. If a selected memo is unlinked, unrefunded or manually adjusted, the form explains why only ordinary PDFs are available. The same check hides those electronic links from the customer account. For products choose one active store. **Separate PDF files** creates one per record. **Combined PDF files** splits the selection into groups of up to 25. A consolidated picking list combines allocations within each group. An order packet creates one PDF per order. Electronic documents always have separate files.
3. Select **Queue print job**. The page shows progress, attempts and expiry in UTC. You may leave. To return, use **Print jobs & history** in the editor or **Sales → Operations → PDF Document Center**. The list refreshes periodically while a visible job is active, for up to 15 minutes. Choose **Refresh** to resume.
4. Select **Download ZIP** when ready. Each job is limited to 64 MiB of rendered content and 64 MiB of ZIP data. A failed record prevents publication of a partial archive. Select the job number for its event history.

The worker uses current source records and the published layout revisions captured at submission for new jobs, and reuses preserved invoice originals where applicable. It stages the output in a private operating-system temporary directory and stores the finished ZIP as encrypted chunks in the Magento database. Only the requesting operator can retrieve it. **Cancel** stops queued work or invalidates a running job. A render in progress may finish before the worker discards the files. **Retry** allows up to three attempts in total. **Remove** deletes a finished job and its ZIP, retaining history and any separately preserved invoice originals.

Magento schedules a separate worker process every minute in the `kramkit_pdf_studio` group. If your scheduler runs individual groups, include `bin/magento cron:run --group=kramkit_pdf_studio` every minute. Each invocation processes at most one job and cleans expired entries. A worker that reports no progress for 30 minutes is marked failed on the next sweep. To process one queued job manually, run `bin/magento kramkit:pdf:work`. It can process a real pending selection.

## Export history and retention

Use **Export history** on the jobs page to filter by document, format, channel, event, date range or job ID. Apply the filters before **Download filtered CSV**. Narrow the date range if more than 5,000 events match. Times are UTC. The history records event time, operator and job IDs where available, type, format, channel, outcome, count and byte size. It excludes customer names, addresses and document contents. Individual events can carry internal source and store IDs plus the resolved layout revision. The center resolves document numbers only with source permission. Use **Print again** to generate an eligible copy, or **Download original** with audit access for a preserved file. Review failed email attachments before sending a replacement. Magento may have sent the rest of the message.

Operators see their own events. **Review and export all document history** also shows other operators, background activity and unassigned events such as customer downloads. This permission never grants access to another operator's ZIP. A generated event records successful file creation. A downloaded event records retrieval of the archive by Magento. Neither proves receipt by the customer. Sample previews are excluded. History is operational and best effort. A logging outage does not block sales email.

Under **Stores → Configuration → Sales → KramKit PDF Studio → Background printing and export history**, set job retention to 1–168 hours from submission (default 24) and event retention to 1–365 days (default 30). Job expiry is fixed when submitted. History uses the current cutoff. Keep cron running for cleanup. Maintain any required permanent copies separately.

## Troubleshooting

| Symptom | Next check |
| --- | --- |
| The menu is missing | Check the editor role, refresh configuration caches and start a fresh admin session. |
| The wrong design prints | Check the type, published revision, payment code, store and priority with Check routing. |
| The new PDF does not open | Allow the preview tab and check the response or Magento log for a validation error. |
| No sample can be rendered | Confirm the Composer dependencies, GD, mbstring and writable operating-system temporary storage. |
| An electronic invoice is blocked | Run Check invoice data. Confirm seller identity, buyer reference, payment mapping and VAT treatment for the invoice store view. |
| A glyph is missing | Verify font coverage on the target server and test the actual localized text. |
| An image is absent | Check local media access, supported encoding, 5 MiB input limit and 16-megapixel limit. |
| An uploaded PDF fails to load | Export a flat, unencrypted PDF 1.4. Use up to two pages for a background or ten pages for an insert, each file up to 512 KiB. |
| Labels miss the stock | Compare the PDF paper size, grid, margins and start slot with the stock. Print at actual size. |
| A template validation check fails | Close the reported tag, verify the section tokens and check for unsupported CSS. |
| An attachment is missing | Check store scope, event type, the published terms body and the transport implementation. |
| A job stays queued | Check the `kramkit_pdf_studio` cron group and the queue length. Run one worker from the command line if appropriate. |
| A job fails | Review its hint. Check store formats, native permissions and the next record individually. Split oversized runs. |
| A credit note is unavailable | Verify the original invoice link, refunded state, electronic credit switch, channel, role and recorded refund amounts. |
| A preserved invoice cannot be printed | Check the invoice and store IDs, archive access and whether the original was purged. Try a single reprint when a native batch spans stores. |
| A stock worksheet rejects the selection | Check the store view, website assignments, assigned stock, role and 50-product limit. |
| The batch fails | Reduce the selection, confirm all stores are enabled and inspect oversized documents. |

Run `bin/magento kramkit:pdf:check --store=default --published --readiness` for each store. It checks access to the nine PDF Studio tables, Magento encryption, idle jobs and recent print cron activity. The queue checks cover all stores. With `--require-cron` the command fails if either the batch or automatic printing worker has no recorded success within 15 minutes. This is useful after a scheduled deployment. A successful cron invocation alone does not establish that each individual print job succeeded. Inspect **PDF Document Center** for failed jobs.

Use `bin/magento kramkit:pdf:check --store=default --published` to render and parse the built-in examples and applicable published profiles without sending messages or writing generated customer PDFs. Add `--type=invoice` to isolate one document family. The synchronous limit is 500 input lines per sales document and 800,000 bytes of generated layout markup excluding image bytes. Test resource usage with the largest expected orders before enabling automatic email attachments.
