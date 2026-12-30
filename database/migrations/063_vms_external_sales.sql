-- FRCS VMS: a company may accept sales already signed by another system (a POS). The ERP records their fiscal number
-- (fiscal_documents.status = 'external') and never signs them.
ALTER TABLE `vms_settings` ADD COLUMN IF NOT EXISTS `accept_external` tinyint(1) NOT NULL DEFAULT 0;
CREATE INDEX IF NOT EXISTS `idx_fiscal_number` ON `fiscal_documents` (`tenant_id`, `sdc_invoice_number`);
