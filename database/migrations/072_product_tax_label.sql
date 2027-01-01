-- A product's usual FRCS tax label: picking the product on a sale fills the line's label and rate.
ALTER TABLE `product_list` ADD COLUMN IF NOT EXISTS `tax_label` varchar(10) DEFAULT NULL;
