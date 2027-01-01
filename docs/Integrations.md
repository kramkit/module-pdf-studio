# KramKit module integrations

Select connected fields under **Data & tax → Connected order fields** in a sales profile. Enable each connection in the intended store view under **Stores → Configuration → Sales → KramKit PDF Studio → KramKit document fields**. The source module must be enabled and the profile must select the field. A connection with no eligible value leaves the field blank. Publish the profile after reviewing its PDF with a permitted test order. Preserve issued invoice originals when testing revisions.

| Module | Available data | Documents |
| --- | --- | --- |
| Request Quote | The request number and accepted revision recorded on the converted order | Order, proforma, invoice and credit memo |
| Gift Cards | The applied gift tender amount persisted on that order, invoice or credit memo, in its order currency | Order, invoice and credit memo |
| EU VAT | The storefront VAT note saved with an applied treatment when the order was placed | Order and proforma. Invoice and credit memo totals can already display the companion module’s native Magento PDF note. |
| Checkout Fields | Approved checkout option labels and dates saved on the order | Order, proforma, live invoice and credit memo |
| Order Editor | The store-local date of the latest applied item edit for the order | Order and proforma |
| Shipment Tracking | A package count by current storefront delivery status | Order |

Gift tender is an informational field. Reconcile the merchant's recorded sales totals and choose whether to place the field under Details or Totals. A shipment status is a snapshot at rendering time. Native shipment PDFs can already show the shipment's carrier and tracking number through the existing tracking field. Use Shipment Tracking for the current status and delivery history.

## Approve Checkout Fields aliases

Define the aliases in a deployment-owned module's `etc/di.xml`. Prefix each approved field code with `checkout_` and assign its PDF label. In the Checkout Fields configuration enable both the customer and document destinations, then place a test order. The settings are recorded with the answer at checkout. Approved answer types are Select, Radio, Multiselect, Checkbox and Date. The connection runs for administrators who have permission to view answers and signed-in customers who own the order. Preserved invoice originals, background jobs and mail without a verified owner context omit these fields.

```xml
<type name="KramKit\PdfStudio\Model\Data\Ecosystem">
    <arguments>
        <argument name="checkoutFields" xsi:type="array">
            <item name="checkout_delivery_window" xsi:type="string">Delivery window</item>
        </argument>
    </arguments>
</type>
```

## Delivery through Email Templates

Email Templates can attach an invoice, shipment or credit memo through Magento's sales PDF generator. Enable PDF Studio's native document replacement for the corresponding document type and store view to use its published layout in the attachment. Configure the sales PDF rule in Email Templates and verify the attachment against the matching test record and store. Use one attachment rule owner for the same document and message to avoid duplicate attachments. Archived invoices can be checked by comparing the attachment with the original issued PDF.

## AI Assistant

The optional AI Assistant recognizes PDF Studio through its Admin guide and the settings descriptor in `etc/assistant.json`. It can suggest opening Profiles first. AI Assistant has no document rendering or delivery action for PDF Studio. These connections add no provider calls and send no sales records or documents to an AI service.
