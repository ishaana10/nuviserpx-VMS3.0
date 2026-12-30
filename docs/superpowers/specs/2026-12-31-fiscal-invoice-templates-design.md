# FRCS details built into each company's invoice and receipt formats

Status: waiting for approval.

## Intent
A signed sale should print as one professional company document, in the format that company chose, not as an invoice followed by an FRCS till slip.

## Approaches
- A. Invoice and FRCS text block on one page. Lowest accreditation risk, looks pasted on.
- B. Every FRCS field placed in the company's own layout. **Chosen.**

## Found in the code
`TenantDocFormat::template()` reads only `label_color` and `footer_notes`, so PDFs ignore the company's layout, font, text colour and background. The on-screen invoice view applies them. Signed invoices print only from the PDF. This is fixed as part of the work.

## Design
- One PDF renderer (`InvoicePdf`) for all four layouts (standard, spreadsheet, continental, compact), with all tenant template settings, logo and letterhead.
- Fiscal blocks: header band (begin marker, sale/refund type), meta (seller TIN and address as signed, cashier, buyer TIN, cost centre, POS number and time, reference number and time), items with tax labels, payments, tax table, SDC time, SDC invoice number, counter, QR at least 42 mm with link, end marker.
- Values come from the signed FRCS data, never recalculated from the invoice.
- Each signed document (original, copy, refund, pro forma, training) is its own document with the required warning at twice the total's size.
- On-screen invoice view shows the same blocks.
- Till receipt: keeps the FRCS block; adds company logo and footer note.
- Payment receipt: keeps the company format and its existing fiscal invoice reference.
- Unsigned or VMS-off invoices print as they do in the chosen layout, with no fiscal blocks.
- If a field FRCS returned cannot be placed, the FRCS text block is printed instead (option A), so nothing is left out.

## Non-goals
No new template options. No change to what is sent to FRCS. No database change.

## Open with FRCS
May an A4 invoice use its own layout if every element of the FRCS response is shown unchanged?

## Left to the builder
Spacing, column widths, page breaks (one page for short sales), tests.
