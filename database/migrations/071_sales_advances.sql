-- Money received on a quote or sales order before the sale (FRCS Advance invoices). The receipt is a payment_list row;
-- this says which order it belongs to, the VAT in it, and what became of it.
CREATE TABLE IF NOT EXISTS `sales_advances` (
  `payment_id` int(11) NOT NULL,
  `tenant_id` int(11) NOT NULL,
  `order_id` int(11) NOT NULL,
  `tax_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `invoice_id` int(11) DEFAULT NULL,
  `applied_date` date DEFAULT NULL,
  `apply_journal_id` int(11) DEFAULT NULL,
  `refunded_date` date DEFAULT NULL,
  `by_mistake` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`payment_id`),
  KEY `idx_advance_order` (`tenant_id`, `order_id`),
  KEY `idx_advance_invoice` (`tenant_id`, `invoice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
