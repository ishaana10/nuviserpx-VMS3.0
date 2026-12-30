-- One row per counter sale, keyed by the form's one-time token, so the same sale is never entered twice.
CREATE TABLE IF NOT EXISTS `cash_sales` (
  `tenant_id` int(11) NOT NULL,
  `token` char(32) NOT NULL,
  `invoice_id` int(11) DEFAULT NULL,
  `payment_id` int(11) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`tenant_id`,`token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
