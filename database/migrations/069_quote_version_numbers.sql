-- A revised quote keeps its number as a new version, so the number is unique per version. The new key is added before the old one is dropped.
CREATE UNIQUE INDEX IF NOT EXISTS `tenant_order_no_version` ON `sales_order_list` (`tenant_id`, `order_no`, `version`);
ALTER TABLE `sales_order_list` DROP INDEX `tenant_order_no`;
