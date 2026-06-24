<?php
include '_conn.php';

$sqls = [
    "CREATE TABLE IF NOT EXISTS `factory_customer` (
      `customer_Id` varchar(20) NOT NULL,
      `name` varchar(50) NOT NULL,
      `type` varchar(50) NOT NULL,
      `contact` varchar(10) NOT NULL,
      `date` date NOT NULL,
      `created_by` varchar(50) NOT NULL,
      `created_for` varchar(50) NOT NULL,
      `father_name` varchar(20) DEFAULT NULL,
      `address` varchar(200) DEFAULT NULL,
      PRIMARY KEY (`customer_Id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",

    "CREATE TABLE IF NOT EXISTS `factory_invoice` (
      `invoice_id` varchar(20) NOT NULL,
      `customer_Id` varchar(20) DEFAULT NULL,
      `customer_name` varchar(50) NOT NULL,
      `gstin` varchar(20) DEFAULT NULL,
      `document_type` enum('with GST','without GST') NOT NULL,
      `date` date NOT NULL,
      `due_date` date NOT NULL,
      `tax_rate` enum('5','12','18','28') NOT NULL,
      `item_name` text NOT NULL,
      `description` text DEFAULT NULL,
      `quantity` text NOT NULL,
      `unit` text DEFAULT NULL,
      `price` text NOT NULL,
      `total` text NOT NULL,
      `notes` text DEFAULT NULL,
      `subtotal` decimal(10,2) NOT NULL,
      `GST_amount` decimal(10,2) NOT NULL,
      `grand_total` decimal(10,2) NOT NULL,
      `paid_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
      `balance_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
      `Sales_Id` varchar(20) NOT NULL,
      `payment_id` varchar(20) NOT NULL,
      `payment_method` varchar(50) NOT NULL,
      `created_by` varchar(50) NOT NULL,
      `created_for` varchar(50) NOT NULL,
      `status` enum('Completed','Pending','Refund') NOT NULL,
      `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`Sales_Id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",

    "CREATE TABLE IF NOT EXISTS `factory_sales_return` (
      `sales_return_id` varchar(20) NOT NULL,
      `customer_name` varchar(50) NOT NULL,
      `original_invoice_id` varchar(20) DEFAULT NULL,
      `date` date NOT NULL,
      `tax_rate` enum('5','12','18','28') NOT NULL,
      `item` text NOT NULL,
      `description` text DEFAULT NULL,
      `quantity` text NOT NULL,
      `unit` text DEFAULT NULL,
      `price` text NOT NULL,
      `total` text NOT NULL,
      `notes` text DEFAULT NULL,
      `subtotal` decimal(10,2) NOT NULL,
      `GST_amount` decimal(10,2) NOT NULL,
      `Grand_total` decimal(10,2) NOT NULL,
      `payment_method` enum('Digital payment','Cash','BNPL','Payment gateway') NOT NULL,
      `created_by` varchar(50) NOT NULL,
      `created_for` varchar(50) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",

    "CREATE TABLE IF NOT EXISTS `factory_invoice_payments` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `invoice_id` varchar(20) NOT NULL,
      `payment_date` date NOT NULL,
      `amount` decimal(10,2) NOT NULL,
      `payment_method` varchar(50) NOT NULL,
      `notes` text DEFAULT NULL,
      `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",

    "CREATE TABLE IF NOT EXISTS `factory_customer_advances` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `customer_Id` varchar(20) NOT NULL,
      `customer_name` varchar(50) NOT NULL,
      `amount` decimal(10,2) NOT NULL,
      `date` date NOT NULL,
      `type` enum('Taken','Refunded') NOT NULL,
      `payment_method` varchar(50) NOT NULL,
      `notes` text DEFAULT NULL,
      `created_for` varchar(50) NOT NULL,
      `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
];

foreach ($sqls as $sql) {
    if ($conn->query($sql) === TRUE) {
        echo "Table operation successful.\n";
    } else {
        echo "Error: " . $conn->error . "\n";
    }
}
?>
