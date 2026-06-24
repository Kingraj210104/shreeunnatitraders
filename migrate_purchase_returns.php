<?php
include '_conn.php';

// Helper function to check if column exists
function columnExists($conn, $table, $column) {
    $result = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
    return $result && $result->num_rows > 0;
}

$table = 'purchase_return';

// 1. Add original_invoice_id
if (!columnExists($conn, $table, 'original_invoice_id')) {
    $sql = "ALTER TABLE `$table` ADD COLUMN `original_invoice_id` VARCHAR(20) DEFAULT NULL AFTER `sales_return_id`";
    if ($conn->query($sql) === TRUE) {
        echo "Added column 'original_invoice_id' to '$table'.\n";
    } else {
        echo "Error adding column 'original_invoice_id': " . $conn->error . "\n";
    }
} else {
    echo "Column 'original_invoice_id' already exists.\n";
}

// 2. Add unit
if (!columnExists($conn, $table, 'unit')) {
    $sql = "ALTER TABLE `$table` ADD COLUMN `unit` TEXT DEFAULT NULL AFTER `quantity`";
    if ($conn->query($sql) === TRUE) {
        echo "Added column 'unit' to '$table'.\n";
    } else {
        echo "Error adding column 'unit': " . $conn->error . "\n";
    }
} else {
    echo "Column 'unit' already exists.\n";
}

// 3. Add created_by
if (!columnExists($conn, $table, 'created_by')) {
    $sql = "ALTER TABLE `$table` ADD COLUMN `created_by` VARCHAR(50) DEFAULT '' AFTER `payment_method`";
    if ($conn->query($sql) === TRUE) {
        echo "Added column 'created_by' to '$table'.\n";
    } else {
        echo "Error adding column 'created_by': " . $conn->error . "\n";
    }
} else {
    echo "Column 'created_by' already exists.\n";
}

// 4. Add created_for
if (!columnExists($conn, $table, 'created_for')) {
    $sql = "ALTER TABLE `$table` ADD COLUMN `created_for` VARCHAR(50) DEFAULT '' AFTER `created_by`";
    if ($conn->query($sql) === TRUE) {
        echo "Added column 'created_for' to '$table'.\n";
    } else {
        echo "Error adding column 'created_for': " . $conn->error . "\n";
    }
} else {
    echo "Column 'created_for' already exists.\n";
}

echo "Migration finished.\n";
?>
