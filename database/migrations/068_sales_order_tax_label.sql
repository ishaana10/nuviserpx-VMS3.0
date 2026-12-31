-- The FRCS tax label chosen on a sales order / pro forma line (same as invoice_items.tax_label).
ALTER TABLE `sales_order_items` ADD COLUMN IF NOT EXISTS `tax_label` varchar(10) DEFAULT NULL;
