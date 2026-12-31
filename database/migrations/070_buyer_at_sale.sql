-- The buyer's TIN and cost centre given at the sale (FRCS buyerId and buyerCostCenterId). Empty: the customer record's TIN.
ALTER TABLE `invoice_list` ADD COLUMN IF NOT EXISTS `buyer_tin` varchar(20) DEFAULT NULL;
ALTER TABLE `invoice_list` ADD COLUMN IF NOT EXISTS `buyer_cost_center` varchar(50) DEFAULT NULL;
