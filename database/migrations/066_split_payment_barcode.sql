-- Split payment on one sale (the FRCS payment list, as JSON) and the GTIN barcode of a product. Safe to run again.
ALTER TABLE `invoice_list` ADD COLUMN IF NOT EXISTS `fiscal_payments` text DEFAULT NULL;
ALTER TABLE `product_list` ADD COLUMN IF NOT EXISTS `barcode` varchar(14) DEFAULT NULL;
CREATE INDEX IF NOT EXISTS `idx_product_barcode` ON `product_list` (`tenant_id`, `barcode`);
