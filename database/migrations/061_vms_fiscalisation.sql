-- FRCS VMS: per-company connection settings, and one record per fiscal document sent to FRCS.
CREATE TABLE IF NOT EXISTS `vms_settings` (
  `tenant_id` int(11) NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 0,
  `environment` varchar(12) NOT NULL DEFAULT 'sandbox',
  `vsdc_url` varchar(255) NOT NULL,
  `pfx_enc` mediumtext NOT NULL,
  `pfx_password_enc` text NOT NULL,
  `pac_enc` varchar(255) NOT NULL DEFAULT '',
  `cert_subject` varchar(190) DEFAULT NULL,
  `cert_expires_at` datetime DEFAULT NULL,
  `ca_pem` mediumtext NOT NULL,
  `tax_rates_json` mediumtext DEFAULT NULL,
  `tax_rates_at` datetime DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `fiscal_documents` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `tenant_id` int(11) NOT NULL,
  `source_type` varchar(12) NOT NULL,
  `source_id` int(11) NOT NULL,
  `invoice_type` varchar(10) NOT NULL DEFAULT 'normal',
  `transaction_type` varchar(6) NOT NULL DEFAULT 'sale',
  `copy_no` int(11) NOT NULL DEFAULT 0,
  `request_id` char(32) NOT NULL,
  `status` varchar(8) NOT NULL DEFAULT 'failed',
  `sdc_invoice_number` varchar(60) DEFAULT NULL,
  `sdc_time` varchar(40) DEFAULT NULL,
  `total` decimal(18,4) DEFAULT NULL,
  `request_json` mediumtext DEFAULT NULL,
  `response_json` mediumtext DEFAULT NULL,
  `error_message` varchar(1000) DEFAULT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fiscal_source` (`tenant_id`,`source_type`,`source_id`,`invoice_type`,`transaction_type`,`copy_no`),
  UNIQUE KEY `uq_fiscal_request` (`request_id`),
  KEY `idx_fiscal_status` (`tenant_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `tax_codes` ADD COLUMN IF NOT EXISTS `fiscal_label` varchar(10) DEFAULT NULL;

-- Accredited POS number (accreditation number/version), the FRCS label chosen on a line, and how a sale was paid.
ALTER TABLE `vms_settings` ADD COLUMN IF NOT EXISTS `pos_number` varchar(60) NOT NULL DEFAULT '';
ALTER TABLE `invoice_items` ADD COLUMN IF NOT EXISTS `tax_label` varchar(10) DEFAULT NULL;
ALTER TABLE `invoice_list` ADD COLUMN IF NOT EXISTS `fiscal_payment_type` varchar(10) DEFAULT NULL;

-- When signing was switched on (earlier invoices are not signed), where each record was sent, and when it was last tried.
ALTER TABLE `vms_settings` ADD COLUMN IF NOT EXISTS `enabled_at` datetime DEFAULT NULL;
ALTER TABLE `fiscal_documents` ADD COLUMN IF NOT EXISTS `environment` varchar(12) NOT NULL DEFAULT '';
ALTER TABLE `fiscal_documents` ADD COLUMN IF NOT EXISTS `last_tried_at` datetime DEFAULT NULL;
