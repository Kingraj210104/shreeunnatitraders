<?php
include '_conn.php';

// 1. Add payment_method to purchase_history if not exists
$conn->query("ALTER TABLE purchase_history ADD COLUMN payment_method VARCHAR(50) DEFAULT 'Cash' AFTER grand_total");

// 2. Create retail_vendors table
$sql = "CREATE TABLE IF NOT EXISTS retail_vendors (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_name VARCHAR(150) NOT NULL,
    gstin VARCHAR(20) DEFAULT NULL,
    phone VARCHAR(20) DEFAULT NULL,
    email VARCHAR(100) DEFAULT NULL,
    address TEXT DEFAULT NULL,
    created_for VARCHAR(100) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

if ($conn->query($sql)) {
    echo "retail_vendors table created successfully.\n";
} else {
    echo "Error creating retail_vendors table: " . $conn->error . "\n";
}

echo "Database updates completed.";
?>
