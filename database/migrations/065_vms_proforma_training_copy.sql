-- FRCS VMS: when a signed original was first handed out (printed, PDF, emailed or downloaded on the portal). After
-- that only a signed Copy receipt is given.
ALTER TABLE `fiscal_documents` ADD COLUMN IF NOT EXISTS `issued_at` datetime DEFAULT NULL;

-- The quote / proforma an invoice was raised from, so the normal sale can refer to the fiscal proforma receipt.
ALTER TABLE `invoice_list` ADD COLUMN IF NOT EXISTS `source_order_id` int(11) DEFAULT NULL;

-- Training mode: signed practice sales, kept away from invoices, stock, the ledger and reports.
CREATE TABLE IF NOT EXISTS `training_sales` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `tenant_id` int(11) NOT NULL,
  `token` char(32) NOT NULL,
  `lines_json` mediumtext NOT NULL,
  `total` decimal(18,2) NOT NULL,
  `buyer_tin` varchar(20) NOT NULL DEFAULT '',
  `payment_type` varchar(10) NOT NULL DEFAULT 'cash',
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_training_token` (`tenant_id`,`token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
