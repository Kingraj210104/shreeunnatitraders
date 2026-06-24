<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';
$user_name = $_SESSION['user_name'];

// --- Helper function for Upsert logic ---
function upsertSettings($conn, $table, $fields, $user_name) {
    $columns = array_keys($fields);
    $placeholders = array_fill(0, count($fields), "?");
    $set_clause = implode(" = ?, ", $columns) . " = ?";
    
    // Check if exists
    $check = $conn->prepare("SELECT id FROM $table WHERE created_by = ? LIMIT 1");
    $check->bind_param("s", $user_name);
    $check->execute();
    $res = $check->get_result();
    
    if ($row = $res->fetch_assoc()) {
        // Update
        $types = str_repeat("s", count($fields)) . "i";
        $vals = array_values($fields);
        $vals[] = $row['id'];
        $stmt = $conn->prepare("UPDATE $table SET $set_clause WHERE id = ?");
        $stmt->bind_param($types, ...$vals);
    } else {
        // Insert
        $cols = implode(", ", $columns) . ", created_by";
        $pls = implode(", ", $placeholders) . ", ?";
        $types = str_repeat("s", count($fields)) . "s";
        $vals = array_values($fields);
        $vals[] = $user_name;
        $stmt = $conn->prepare("INSERT INTO $table ($cols) VALUES ($pls)");
        $stmt->bind_param($types, ...$vals);
    }
    return $stmt->execute();
}

// --- POST Handling ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $section = $_POST['section'] ?? '';
    $success = false;

    if ($section === 'General') {
        $fields = [
            'factory_name' => $_POST['factory_name'],
            'address' => $_POST['factory_address'],
            'number' => $_POST['phone_number'],
            'manager' => $_POST['factory_manager'],
            'tax_gstin' => $_POST['tax_gstin'],
            'authorized_signatory' => $_POST['authorized_signatory']
        ];
        $success = upsertSettings($conn, 'factory_general_settings', $fields, $user_name);
    } elseif ($section === 'Production') {
        $fields = [
            'capacity' => $_POST['daily_capacity'],
            'efficiency' => $_POST['target_efficiency'],
            'shift' => $_POST['shift_duration']
        ];
        $success = upsertSettings($conn, 'factory_production_setting', $fields, $user_name);
    } elseif ($section === 'Inventory') {
        $fields = [
            'stock_buffer' => $_POST['stock_buffer'],
            'fifo_method' => isset($_POST['fifo_method']) ? 1 : 0,
            'batch_tracking' => isset($_POST['batch_tracking']) ? 1 : 0,
            'material_expiry' => isset($_POST['material_expiry']) ? 1 : 0
        ];
        $success = upsertSettings($conn, 'factory_inventory_setting', $fields, $user_name);
    } elseif ($section === 'Billing') {
        $fields = [
            'payment_terms' => $_POST['payment_terms'],
            'phone_number_general' => $_POST['currency'], 
            'tax_rate' => $_POST['tax_rate'],
            'downtime_tracking' => isset($_POST['downtime_tracking']) ? 1 : 0
        ];
        $success = upsertSettings($conn, 'factory_billing_setting', $fields, $user_name);
    } elseif ($section === 'Workers') {
        $fields = [
            'daily_capacity' => $_POST['shift_hours'],
            'target_efficiency' => $_POST['overtime_rate_val'],
            'shift_duration' => $_POST['lateness_threshold'],
            'overtime_rate' => $_POST['attendance_method'],
            'downtime_tracking' => isset($_POST['skill_tracking']) ? 1 : 0
        ];
        $success = upsertSettings($conn, 'factory_workers_setting', $fields, $user_name);
    }

    if ($success) {
        // --- Handle Logo Upload ---
        if (isset($_FILES['user_logo']) && $_FILES['user_logo']['error'] === UPLOAD_ERR_OK) {
            $fileTmpPath = $_FILES['user_logo']['tmp_name'];
            $fileName = $_FILES['user_logo']['name'];
            $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

            if (in_array($fileExtension, $allowedExtensions)) {
                // Fetch User_ID for folder path, fallback to sanitized user_name
                $u_stmt = $conn->prepare("SELECT User_ID FROM user_management WHERE User_Name = ? LIMIT 1");
                $u_stmt->bind_param("s", $user_name);
                $u_stmt->execute();
                $u_row = $u_stmt->get_result()->fetch_assoc();
                $u_id = ($u_row && !empty($u_row['User_ID'])) ? $u_row['User_ID'] : preg_replace('/[^a-zA-Z0-9]/', '_', $user_name);

                $uploadDir = '../../public/data/' . $u_id . '/';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }

                $newFileName = 'logo_' . time() . '.' . $fileExtension;
                $destPath = $uploadDir . $newFileName;

                if (move_uploaded_file($fileTmpPath, $destPath)) {
                    // --- Delete old logo ---
                    $old_logo_stmt = $conn->prepare("SELECT user_logo FROM users WHERE user_name = ? LIMIT 1");
                    $old_logo_stmt->bind_param("s", $user_name);
                    $old_logo_stmt->execute();
                    $old_logo_path = $old_logo_stmt->get_result()->fetch_assoc()['user_logo'] ?? '';
                    if (!empty($old_logo_path) && file_exists('../../' . $old_logo_path)) {
                        unlink('../../' . $old_logo_path);
                    }

                    // Update database
                    $dbPath = 'public/data/' . $u_id . '/' . $newFileName;
                    $update_stmt = $conn->prepare("UPDATE users SET user_logo = ? WHERE user_name = ?");
                    $update_stmt->bind_param("ss", $dbPath, $user_name);
                    $update_stmt->execute();
                }
            }
        }

        $_SESSION['msg'] = "Settings saved successfully!";
        echo "<script>window.location.href = 'factory_dashboard.php?page=settings&tab=" . strtolower($section) . "';</script>";
        exit;
    }
}

// --- Helper function for Loading data ---
function fetchData($conn, $table, $user_name) {
    $stmt = $conn->prepare("SELECT * FROM $table WHERE created_by = ? LIMIT 1");
    $stmt->bind_param("s", $user_name);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: [];
}

$gen = fetchData($conn, 'factory_general_settings', $user_name);
$prod = fetchData($conn, 'factory_production_setting', $user_name);
$inv = fetchData($conn, 'factory_inventory_setting', $user_name);
$bill = fetchData($conn, 'factory_billing_setting', $user_name);
$work = fetchData($conn, 'factory_workers_setting', $user_name);

// Fetch Logo
$logo_stmt = $conn->prepare("SELECT user_logo FROM users WHERE user_name = ? LIMIT 1");
$logo_stmt->bind_param("s", $user_name);
$logo_stmt->execute();
$user_data = $logo_stmt->get_result()->fetch_assoc();
$currentLogo = !empty($user_data['user_logo']) ? '../../' . $user_data['user_logo'] : '../../public/unnati_logo.png';

$activeTab = $_GET['tab'] ?? 'general';
?>

<style>
    :root {
        --glass-bg: rgba(255, 255, 255, 0.7);
        --glass-border: rgba(255, 255, 255, 0.3);
        --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    }

    .settings-container {
        padding: 1.5rem;
        background: #f8f9fa;
        min-height: calc(100vh - 60px);
    }

    .glass-card {
        background: var(--glass-bg);
        backdrop-filter: blur(10px);
        border: 1px solid var(--glass-border);
        border-radius: 16px;
        box-shadow: 0 8px 32px rgba(31, 38, 135, 0.05);
        padding: 2rem;
        margin-bottom: 2rem;
    }

    .nav-pills-custom .nav-link {
        color: #6c757d;
        font-weight: 600;
        padding: 0.8rem 1.5rem;
        border-radius: 12px;
        transition: all 0.3s;
        margin-right: 0.5rem;
    }

    .nav-pills-custom .nav-link.active {
        background: var(--primary-gradient);
        color: white;
        box-shadow: 0 4px 15px rgba(118, 75, 162, 0.3);
    }

    .form-label {
        font-weight: 600;
        font-size: 0.85rem;
        color: #495057;
        margin-bottom: 0.5rem;
        text-transform: uppercase;
        letter-spacing: 0.5px;
    }

    .form-control, .form-select {
        border-radius: 10px;
        padding: 0.7rem 1rem;
        border: 1px solid #dee2e6;
        background: rgba(255, 255, 255, 0.9);
    }

    .form-control:focus {
        box-shadow: 0 0 0 0.25rem rgba(118, 75, 162, 0.15);
        border-color: #764ba2;
    }

    .section-title {
        font-size: 1.5rem;
        font-weight: 800;
        background: var(--primary-gradient);
        -webkit-background-clip: text;
        -webkit-text-fill-color: transparent;
        margin-bottom: 0.5rem;
    }

    .section-subtitle {
        color: #6c757d;
        font-size: 0.9rem;
        margin-bottom: 2rem;
    }

    .btn-save {
        background: var(--primary-gradient);
        border: none;
        padding: 0.8rem 2rem;
        border-radius: 12px;
        font-weight: 700;
        color: white;
        transition: transform 0.2s;
    }

    .btn-save:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 15px rgba(118, 75, 162, 0.4);
    }
</style>

<div class="settings-container">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="fw-bold mb-0">Factory Command Center</h1>
            <p class="text-muted mb-0">Configuration & Operational Settings</p>
        </div>
        <?php if (isset($_SESSION['msg'])): ?>
            <div class="alert alert-success alert-dismissible fade show mb-0 py-2 px-4 shadow-sm border-0" role="alert" style="border-radius: 12px;">
                <i class="fas fa-check-circle me-2"></i> <?= $_SESSION['msg'] ?>
                <button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button>
            </div>
            <?php unset($_SESSION['msg']); ?>
        <?php endif; ?>
    </div>

    <!-- Navigation Tabs -->
    <ul class="nav nav-pills nav-pills-custom mb-4" id="factorySettingsTabs">
        <li class="nav-item">
            <button class="nav-link <?= $activeTab === 'general' ? 'active' : '' ?>" data-bs-toggle="pill" data-bs-target="#tab-general"><i class="fas fa-building me-2"></i> General</button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?= $activeTab === 'production' ? 'active' : '' ?>" data-bs-toggle="pill" data-bs-target="#tab-production"><i class="fas fa-industry me-2"></i> Production</button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?= $activeTab === 'inventory' ? 'active' : '' ?>" data-bs-toggle="pill" data-bs-target="#tab-inventory"><i class="fas fa-boxes me-2"></i> Inventory</button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?= $activeTab === 'billing' ? 'active' : '' ?>" data-bs-toggle="pill" data-bs-target="#tab-billing"><i class="fas fa-file-invoice-dollar me-2"></i> Billing</button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?= $activeTab === 'workers' ? 'active' : '' ?>" data-bs-toggle="pill" data-bs-target="#tab-workers"><i class="fas fa-users-cog me-2"></i> Workforce</button>
        </li>
    </ul>

    <div class="tab-content">
        <!-- General Tab -->
        <div class="tab-pane fade <?= $activeTab === 'general' ? 'show active' : '' ?>" id="tab-general">
            <div class="glass-card">
                <h2 class="section-title">Factory Identity</h2>
                <p class="section-subtitle">Core information used on receipts, bills, and outgoing documents.</p>
                
                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="section" value="General">
                    <div class="row g-4">
                        <div class="col-md-6">
                            <label class="form-label">Factory Name</label>
                            <input type="text" name="factory_name" class="form-control" placeholder="e.g. Unnati Wires Factory" value="<?= $gen['factory_name'] ?? '' ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">GSTIN Number</label>
                            <input type="text" name="tax_gstin" class="form-control" placeholder="e.g. 27AAAAA0000A1Z5" value="<?= $gen['tax_gstin'] ?? '' ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label">Full Factory Address</label>
                            <textarea name="factory_address" class="form-control" rows="3" placeholder="Street, City, State, ZIP..."><?= $gen['address'] ?? '' ?></textarea>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Contact Number</label>
                            <input type="text" name="phone_number" class="form-control" placeholder="Primary phone number" value="<?= $gen['number'] ?? '' ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Factory Manager</label>
                            <input type="text" name="factory_manager" class="form-control" placeholder="Manager handle" value="<?= $gen['manager'] ?? '' ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Authorized Signatory</label>
                            <input type="text" name="authorized_signatory" class="form-control" placeholder="Name for signatures" value="<?= $gen['authorized_signatory'] ?? '' ?>">
                        </div>
                        <div class="col-12 mt-4">
                            <label class="form-label">Business Logo</label>
                            <div class="d-flex align-items-center gap-4 p-3 bg-white rounded-3 border">
                                <img src="<?= $currentLogo ?>" alt="Logo Preview" class="img-thumbnail" style="width: 80px; height: 80px; object-fit: contain;">
                                <div class="flex-grow-1">
                                    <input type="file" name="user_logo" class="form-control mb-1" accept="image/*">
                                    <small class="text-muted">Recommended size: 200x200px (PNG, JPG, WebP)</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-12 text-end">
                            <button type="submit" class="btn btn-save"><i class="fas fa-save me-2"></i> Update Identity</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Production Tab -->
        <div class="tab-pane fade <?= $activeTab === 'production' ? 'show active' : '' ?>" id="tab-production">
            <div class="glass-card">
                <h2 class="section-title">Production Metrics</h2>
                <p class="section-subtitle">Set production benchmarks and shift defaults.</p>
                
                <form method="POST">
                    <input type="hidden" name="section" value="Production">
                    <div class="row g-4">
                        <div class="col-md-4">
                            <label class="form-label">Daily Capacity (Units)</label>
                            <input type="number" name="daily_capacity" class="form-control" value="<?= $prod['capacity'] ?? '' ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Target Efficiency (%)</label>
                            <input type="number" name="target_efficiency" class="form-control" value="<?= $prod['efficiency'] ?? '' ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Shift Duration (Hours)</label>
                            <input type="number" name="shift_duration" class="form-control" value="<?= $prod['shift'] ?? '' ?>">
                        </div>
                        <div class="col-12 text-end">
                            <button type="submit" class="btn btn-save"><i class="fas fa-save me-2"></i> Save Benchmarks</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Inventory Tab -->
        <div class="tab-pane fade <?= $activeTab === 'inventory' ? 'show active' : '' ?>" id="tab-inventory">
            <div class="glass-card">
                <h2 class="section-title">Stock Preferences</h2>
                <p class="section-subtitle">Control inventory flow and tracking methods.</p>
                
                <form method="POST">
                    <input type="hidden" name="section" value="Inventory">
                    <div class="row g-4">
                        <div class="col-md-6">
                            <label class="form-label">Default Stock Buffer (%)</label>
                            <input type="number" name="stock_buffer" class="form-control" value="<?= $inv['stock_buffer'] ?? '10' ?>">
                        </div>
                        <div class="col-md-6 d-flex flex-column gap-3 pt-4">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="fifo_method" <?= !empty($inv['fifo_method']) ? 'checked' : '' ?>>
                                <label class="form-check-label fw-bold">Use FIFO (First In, First Out)</label>
                            </div>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="batch_tracking" <?= !empty($inv['batch_tracking']) ? 'checked' : '' ?>>
                                <label class="form-check-label fw-bold">Enable Batch ID Tracking</label>
                            </div>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="material_expiry" <?= !empty($inv['material_expiry']) ? 'checked' : '' ?>>
                                <label class="form-check-label fw-bold">Track Material Expiry Dates</label>
                            </div>
                        </div>
                        <div class="col-12 text-end">
                            <button type="submit" class="btn btn-save"><i class="fas fa-save me-2"></i> Save Inventory Logic</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Billing Tab -->
        <div class="tab-pane fade <?= $activeTab === 'billing' ? 'show active' : '' ?>" id="tab-billing">
            <div class="glass-card">
                <h2 class="section-title">Financial & Tax Defaults</h2>
                <p class="section-subtitle">Set default payment terms and tax rates for vouchers.</p>
                
                <form method="POST">
                    <input type="hidden" name="section" value="Billing">
                    <div class="row g-4">
                        <div class="col-md-4">
                            <label class="form-label">Payment Terms (Days)</label>
                            <input type="number" name="payment_terms" class="form-control" value="<?= $bill['payment_terms'] ?? '30' ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Default Currency</label>
                            <input type="text" name="currency" class="form-control" value="<?= $bill['phone_number_general'] ?? 'INR (₹)' ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Standard Tax Rate (%)</label>
                            <input type="number" name="tax_rate" class="form-control" value="<?= $bill['tax_rate'] ?? '18' ?>">
                        </div>
                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="downtime_tracking" <?= !empty($bill['downtime_tracking']) ? 'checked' : '' ?>>
                                <label class="form-check-label fw-bold">Automate Downtime Pricing</label>
                            </div>
                        </div>
                        <div class="col-12 text-end">
                            <button type="submit" class="btn btn-save"><i class="fas fa-save me-2"></i> Save Financials</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Workforce Tab -->
        <div class="tab-pane fade <?= $activeTab === 'workers' ? 'show active' : '' ?>" id="tab-workers">
            <div class="glass-card">
                <h2 class="section-title">Workforce Management</h2>
                <p class="section-subtitle">Configure attendance methods and payroll defaults.</p>
                
                <form method="POST">
                    <input type="hidden" name="section" value="Workers">
                    <div class="row g-4">
                        <div class="col-md-4">
                            <label class="form-label">Standard Shift Hours</label>
                            <input type="number" name="shift_hours" class="form-control" value="<?= $work['daily_capacity'] ?? '8' ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Overtime Multiplier</label>
                            <input type="text" name="overtime_rate_val" class="form-control" value="<?= $work['target_efficiency'] ?? '1.5' ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Lateness Threshold (Min)</label>
                            <input type="number" name="lateness_threshold" class="form-control" value="<?= $work['shift_duration'] ?? '15' ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Attendance Verification Method</label>
                            <select name="attendance_method" class="form-select">
                                <option value="RFID Card" <?= ($work['overtime_rate'] ?? '') == 'RFID Card' ? 'selected' : '' ?>>RFID Card</option>
                                <option value="Biometric" <?= ($work['overtime_rate'] ?? '') == 'Biometric' ? 'selected' : '' ?>>Biometric</option>
                                <option value="Manual Entry" <?= ($work['overtime_rate'] ?? '') == 'Manual Entry' ? 'selected' : '' ?>>Manual Entry</option>
                            </select>
                        </div>
                        <div class="col-md-6 pt-4 d-flex align-items-center">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="skill_tracking" <?= !empty($work['downtime_tracking']) ? 'checked' : '' ?>>
                                <label class="form-check-label fw-bold">Active Skill Matrix Tracking</label>
                            </div>
                        </div>
                        <div class="col-12 text-end">
                            <button type="submit" class="btn btn-save"><i class="fas fa-save me-2"></i> Update Workforce Policy</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
    // Tab switching persistence or visual enhancement could go here
</script>