-- FRCS VMS retry queue: when each unsigned document is tried again, and whether someone has to fix something first.
ALTER TABLE `fiscal_documents` ADD COLUMN IF NOT EXISTS `next_retry_at` datetime DEFAULT NULL;
ALTER TABLE `fiscal_documents` ADD COLUMN IF NOT EXISTS `retry_count` int(11) NOT NULL DEFAULT 0;
ALTER TABLE `fiscal_documents` ADD COLUMN IF NOT EXISTS `needs_action` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `vms_settings` ADD COLUMN IF NOT EXISTS `queue_run_at` datetime DEFAULT NULL;

-- Which certificate a company uploaded, so one company's cannot be used for another in production.
ALTER TABLE `vms_settings` ADD COLUMN IF NOT EXISTS `cert_fingerprint` char(64) NOT NULL DEFAULT '';

-- How an invoice's amounts were entered, so editing it keeps them that way.
ALTER TABLE `invoice_list` ADD COLUMN IF NOT EXISTS `tax_type` varchar(10) DEFAULT NULL;
