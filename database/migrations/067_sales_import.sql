-- Sales imported from a file: one row per company and sale reference, so importing the same file again never makes
-- (or signs) a second invoice.
CREATE TABLE IF NOT EXISTS `sales_imports` (
  `tenant_id` int(11) NOT NULL,
  `sale_ref` varchar(60) NOT NULL,
  `content_hash` char(64) NOT NULL,
  `invoice_id` int(11) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`tenant_id`,`sale_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
