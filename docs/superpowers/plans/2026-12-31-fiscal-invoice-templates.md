# Fiscal details in tenant invoice formats - plan
Spec: ../specs/2026-12-31-fiscal-invoice-templates-design.md

Constraints: values come from the FRCS journal unchanged; anything unrecognised prints the whole journal block;
warning at twice the total size; QR at least 42 mm; no DB change; PDFs never written to disk.

1. TenantDocFormat::template() returns all template settings (test: layout/font/colour reach the PDF).
2. App\Support\FiscalJournal::parse(string): ?array (test: real sandbox journals; unknown line => null).
3. App\Support\FiscalInvoicePdf::draw(); InvoicePdf::render() uses it for signed documents (test: sale, copy, refund, fallback).
4. Pro forma / training receipt page streams the same A4 PDF; screen view uses FiscalInvoiceHtml.
5. Till receipt: company logo and footer note.
6. Sample PDFs in all four layouts, full test run, review.

Review focus: wrapped item names; several payments; buyer TIN and reference lines; very long sales spanning pages; journal with an unexpected line.
