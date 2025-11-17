<?php
session_start();
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Database configuration
define('DB_HOST', 'localhost');
define('DB_USER', 'hotelpavieshpark_gifts');
define('DB_PASS', 'Developer@2025');
define('DB_NAME', 'hotelpavieshpark_modern');

// Company details - UPDATED TO MATCH IMAGE
define('COMPANY_NAME', 'Modern Gifts');
define('COMPANY_ADDRESS', 'MODERN GIFTS & MODERN SHOP Koottapalli<br>Coilony, Tiruchengode<br>Namakkal ( D.T), , Tamil Nadu - 637214');
define('COMPANY_PHONE', '9486978811');
define('COMPANY_EMAIL', 'modernofficial@gmail.com');
define('COMPANY_GST', '33AAAAA0000A1Z5');
define('COMPANY_PAN', 'AAAAA0000A');

// Printer settings
define('DEFAULT_PRINTER_TYPE', 'thermal');
define('PRINTER_SETTINGS', [
    'thermal' => [
        'width' => '80mm',
        'font_size' => '8px',
        'margin' => '2mm 1mm',
        'table_font_size' => '7px',
        'line_height' => '1.1',
        'max_chars' => 42,
        'page_size' => 'A4',
        'padding' => '1mm'
    ],
    'inkjet' => [
        'width' => '210mm',
        'font_size' => '12px',
        'margin' => '10mm',
        'table_font_size' => '10px',
        'line_height' => '1.4',
        'max_chars' => 100,
        'page_size' => 'A4',
        'padding' => '3mm'
    ],
    'laser' => [
        'width' => '210mm',
        'font_size' => '11px',
        'margin' => '10mm',
        'table_font_size' => '9px',
        'line_height' => '1.3',
        'max_chars' => 100,
        'page_size' => 'A4',
        'padding' => '2mm'
    ]
]);

// Database connection
try {
    $db = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($db->connect_error) {
        throw new Exception("Connection failed: " . $db->connect_error);
    }
    $db->set_charset("utf8mb4");
} catch (Exception $e) {
    die("Database Error: " . $e->getMessage());
}

// Initialize tables
initDatabase($db);

// Handle requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['fetch_shopify_data'])) {
        handleShopifyImport($db);
    }
} else {
    if (isset($_GET['orders'])) {
        $orderNumbers = explode(',', sanitizeInput($_GET['orders']));
        $printerType = isset($_GET['printer']) ? sanitizeInput($_GET['printer']) : 'thermal';
        printBulkInvoices($db, $orderNumbers, $printerType);
    } elseif (isset($_GET['order_number'])) {
        $order_number = sanitizeInput($_GET['order_number']);
        $printerType = isset($_GET['printer']) ? sanitizeInput($_GET['printer']) : 'thermal';
        printSingleInvoice($db, $order_number, $printerType);
    } elseif (isset($_GET['action'])) {
        handleAction($db);
    } else {
        showMainInterface($db);
    }
}

function initDatabase($db) {
    $query = "CREATE TABLE IF NOT EXISTS orders (
        id INT AUTO_INCREMENT PRIMARY KEY,
        order_id VARCHAR(50) UNIQUE,
        order_number VARCHAR(50),
        customer_first_name VARCHAR(100),
        customer_last_name VARCHAR(100),
        customer_email VARCHAR(100),
        phone_number VARCHAR(20),
        shipping_address TEXT,
        billing_address TEXT,
        product_id VARCHAR(50),
        variant_id VARCHAR(50),
        product_name VARCHAR(255),
        product_quantity INT DEFAULT 1,
        product_price DECIMAL(10,2) DEFAULT 0,
        total_price DECIMAL(10,2),
        subtotal DECIMAL(10,2),
        shipping_cost DECIMAL(10,2) DEFAULT 0,
        gst_amount DECIMAL(10,2) DEFAULT 0,
        gst_rate DECIMAL(5,2) DEFAULT 18.00,
        order_date DATETIME,
        order_notes TEXT,
        printed BOOLEAN DEFAULT FALSE,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    
    $db->query($query);
}

function sanitizeInput($input) {
    return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
}

function handleAction($db) {
    $action = sanitizeInput($_GET['action']);
    $id = isset($_GET['id']) ? sanitizeInput($_GET['id']) : null;
    
    switch ($action) {
        case 'view_shopify_data':
            showShopifyData($db);
            break;
        case 'print':
            if ($id) {
                $printerType = isset($_GET['printer']) ? sanitizeInput($_GET['printer']) : 'thermal';
                printInvoiceById($db, $id, $printerType);
            }
            break;
        case 'download':
            if ($id) {
                $printerType = isset($_GET['printer']) ? sanitizeInput($_GET['printer']) : 'thermal';
                downloadInvoice($db, $id, $printerType);
            }
            break;
        case 'mark_printed':
            if ($id) {
                $stmt = $db->prepare("UPDATE orders SET printed = 1 WHERE order_id = ?");
                $stmt->bind_param('s', $id);
                $stmt->execute();
                $stmt->close();
                header("Location: " . $_SERVER['PHP_SELF']);
                exit;
            }
            break;
        case 'delete':
            if ($id) {
                $stmt = $db->prepare("DELETE FROM orders WHERE order_id = ?");
                $stmt->bind_param('s', $id);
                $stmt->execute();
                $stmt->close();
                header("Location: " . $_SERVER['PHP_SELF']);
                exit;
            }
            break;
        default:
            showMainInterface($db);
    }
}

function handleShopifyImport($db) {
    $shopifyData = getShopifyData($db);
    $importCount = 0;
    
    foreach ($shopifyData as $row) {
        // Check if order already exists
        $stmt = $db->prepare("SELECT id FROM orders WHERE order_number = ?");
        $orderNumber = $row['order_number'] ?? 'SHOP-' . substr(uniqid(), -6);
        $stmt->bind_param('s', $orderNumber);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows == 0) {
            $orderId = uniqid();
            $firstName = isset($row['customer_first_name']) ? substr($row['customer_first_name'], 0, 100) : '';
            $lastName = isset($row['customer_last_name']) ? substr($row['customer_last_name'], 0, 100) : '';
            $email = isset($row['customer_email']) ? substr($row['customer_email'], 0, 100) : '';
            $phone = isset($row['phone_number']) ? substr($row['phone_number'], 0, 20) : '';
            
            $shippingAddr = isset($row['shipping_address']) ? $row['shipping_address'] : '';
            $billingAddr = isset($row['billing_address']) ? $row['billing_address'] : $shippingAddr;
            $totalPrice = isset($row['total_price']) ? floatval($row['total_price']) : 0;
            $orderDate = isset($row['created_at']) ? $row['created_at'] : date('Y-m-d H:i:s');
            
            // FIXED: Get actual product_name from custom_orders - NOT product_id!
            $productName = 'Imported Product';
            if (isset($row['product_name']) && !empty($row['product_name']) && !is_numeric($row['product_name'])) {
                $productName = trim($row['product_name']);
            }
            
            $productPrice = isset($row['product_price']) ? floatval($row['product_price']) : $totalPrice;
            $productQty = isset($row['product_quantity']) ? intval($row['product_quantity']) : 1;
            $productId = isset($row['product_id']) ? strval($row['product_id']) : '';
            $variantId = isset($row['variant_id']) ? strval($row['variant_id']) : '';
            
            $insertStmt = $db->prepare("INSERT INTO orders (
                order_id, order_number, customer_first_name, customer_last_name, 
                customer_email, phone_number, shipping_address, billing_address,
                product_id, variant_id, product_name, product_quantity, product_price,
                total_price, order_date, order_notes
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            
            if ($insertStmt) {
                $orderNotes = 'Imported from Shopify - ' . date('Y-m-d H:i:s');
                $insertStmt->bind_param('ssssssssssiddsss', 
                    $orderId, $orderNumber, $firstName, $lastName,
                    $email, $phone, $shippingAddr, $billingAddr,
                    $productId, $variantId, $productName, $productQty, $productPrice,
                    $totalPrice, $orderDate, $orderNotes
                );
                
                if ($insertStmt->execute()) {
                    $importCount++;
                } else {
                    error_log("Insert failed for order $orderNumber: " . $insertStmt->error);
                }
                $insertStmt->close();
            }
        }
        $stmt->close();
    }
    
    $_SESSION['success'] = "Imported $importCount new orders from Shopify";
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

function getShopifyData($db) {
    $data = [];
    // CHANGED: Explicitly select product_name from custom_orders
    $result = $db->query("SELECT * FROM custom_orders ORDER BY created_at DESC LIMIT 100");
    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $data[] = $row;
        }
    }
    return $data;
}

function showMainInterface($db) {
    $orders = [];
    $result = $db->query("SELECT * FROM orders ORDER BY printed ASC, order_date DESC LIMIT 100");
    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $orders[] = $row;
        }
    }
    ?>
<!DOCTYPE html>
<html>
<head>
    <title><?= COMPANY_NAME ?> - Invoice Management</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        .unprinted { background-color: #fff3cd; }
        .action-buttons { display: flex; gap: 5px; justify-content: center; }
    </style>
</head>
<body>
    <div class="container-fluid">
        <header class="py-4 mb-4 border-bottom">
            <div class="d-flex justify-content-between align-items-center">
                <h1><i class="fas fa-receipt"></i> <?= COMPANY_NAME ?> Invoice Management</h1>
                <div class="d-flex gap-2">
                    <a href="?action=view_shopify_data" class="btn btn-info">
                        <i class="fas fa-database"></i> View Shopify Data
                    </a>
                    <form method="post" class="d-inline">
                        <button type="submit" name="fetch_shopify_data" class="btn btn-warning">
                            <i class="fas fa-download"></i> Import from Shopify
                        </button>
                    </form>
                </div>
            </div>
        </header>
        
        <?php if (isset($_SESSION['success'])): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <?= $_SESSION['success']; unset($_SESSION['success']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>
        
        <?php if (isset($_SESSION['debug'])): ?>
        <div class="alert alert-info alert-dismissible fade show">
            <strong>Debug Info:</strong><br>
            <?= $_SESSION['debug']; unset($_SESSION['debug']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>
        
        <?php if (!empty($orders)): 
            $allOrderNumbers = array_column($orders, 'order_number');
            $orderList = implode(',', $allOrderNumbers);
        ?>
        <div class="card mb-4">
            <div class="card-header bg-primary text-white">
                <i class="fas fa-download"></i> Bulk Download Options
            </div>
            <div class="card-body">
                <a href="?orders=<?= urlencode($orderList) ?>&printer=thermal" class="btn btn-success btn-lg me-2" target="_blank">
                    <i class="fas fa-file-download"></i> Download All (<?= count($orders) ?>)
                </a>
                <a href="?orders=<?= urlencode($orderList) ?>&printer=thermal" class="btn btn-info btn-lg me-2" target="_blank">
                    <i class="fas fa-receipt"></i> Thermal
                </a>
                <a href="?orders=<?= urlencode($orderList) ?>&printer=inkjet" class="btn btn-warning btn-lg me-2" target="_blank">
                    <i class="fas fa-print"></i> Inkjet
                </a>
                <a href="?orders=<?= urlencode($orderList) ?>&printer=laser" class="btn btn-secondary btn-lg" target="_blank">
                    <i class="fas fa-print"></i> Laser
                </a>
            </div>
        </div>
        <?php endif; ?>
        
        <div class="table-responsive">
            <table class="table table-striped table-hover">
                <thead class="table-dark">
                    <tr>
                        <th>Order Number</th>
                        <th>Customer</th>
                        <th>Email</th>
                        <th>Total</th>
                        <th>Date</th>
                        <th>Status</th>
                        <th class="text-center">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($orders)): ?>
                    <tr><td colspan="7" class="text-center py-5">
                        <i class="fas fa-inbox fa-3x text-muted mb-3"></i>
                        <p class="lead">No orders found</p>
                    </td></tr>
                    <?php else: foreach ($orders as $order): ?>
                    <tr class="<?= !$order['printed'] ? 'unprinted' : '' ?>">
                        <td><strong><?= htmlspecialchars($order['order_number']) ?></strong></td>
                        <td><?= htmlspecialchars(trim($order['customer_first_name'] . ' ' . $order['customer_last_name'])) ?></td>
                        <td><?= htmlspecialchars($order['customer_email']) ?></td>
                        <td><strong>Rs. <?= number_format($order['total_price'], 2) ?></strong></td>
                        <td><?= date('d-m-Y', strtotime($order['order_date'])) ?></td>
                        <td>
                            <?= $order['printed'] ? '<span class="badge bg-success">Printed</span>' : '<span class="badge bg-warning">Pending</span>' ?>
                        </td>
                        <td>
                            <div class="action-buttons">
                                <div class="dropdown">
                                    <button class="btn btn-sm btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown">
                                        <i class="fas fa-print"></i> Print
                                    </button>
                                    <ul class="dropdown-menu">
                                        <li><a class="dropdown-item" href="?action=print&id=<?= $order['order_id'] ?>&printer=thermal" target="_blank"><i class="fas fa-receipt"></i> Thermal</a></li>
                                        <li><a class="dropdown-item" href="?action=print&id=<?= $order['order_id'] ?>&printer=inkjet" target="_blank"><i class="fas fa-print"></i> Inkjet</a></li>
                                        <li><a class="dropdown-item" href="?action=print&id=<?= $order['order_id'] ?>&printer=laser" target="_blank"><i class="fas fa-print"></i> Laser</a></li>
                                    </ul>
                                </div>
                                <div class="dropdown">
                                    <button class="btn btn-sm btn-success dropdown-toggle" data-bs-toggle="dropdown">
                                        <i class="fas fa-download"></i> Download
                                    </button>
                                    <ul class="dropdown-menu">
                                        <li><a class="dropdown-item" href="?action=download&id=<?= $order['order_id'] ?>&printer=thermal"><i class="fas fa-receipt"></i> Thermal</a></li>
                                        <li><a class="dropdown-item" href="?action=download&id=<?= $order['order_id'] ?>&printer=inkjet"><i class="fas fa-print"></i> Inkjet</a></li>
                                        <li><a class="dropdown-item" href="?action=download&id=<?= $order['order_id'] ?>&printer=laser"><i class="fas fa-print"></i> Laser</a></li>
                                    </ul>
                                </div>
                                <?php if (!$order['printed']): ?>
                                <a href="?action=mark_printed&id=<?= $order['order_id'] ?>" class="btn btn-sm btn-outline-info">
                                    <i class="fas fa-check"></i>
                                </a>
                                <?php endif; ?>
                                <a href="?action=delete&id=<?= $order['order_id'] ?>" class="btn btn-sm btn-outline-danger"
                                   onclick="return confirm('Delete this order?');">
                                    <i class="fas fa-trash"></i>
                                </a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
<?php
}

function showShopifyData($db) {
    $data = getShopifyData($db);
    ?>
<!DOCTYPE html>
<html>
<head>
    <title>Shopify Data - Debug View</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>
    <div class="container-fluid mt-4">
        <div class="d-flex justify-content-between mb-4">
            <h1>Shopify Data (Debug Mode)</h1>
            <a href="?" class="btn btn-secondary">Back</a>
        </div>
        <?php if (empty($data)): ?>
        <div class="alert alert-warning">No data found in custom_orders table</div>
        <?php else: ?>
        <div class="alert alert-info">
            <strong>Debug Info:</strong> Found <?= count($data) ?> orders in custom_orders table
        </div>
        <table class="table table-striped table-bordered">
            <thead class="table-dark">
                <tr>
                    <th>ID</th>
                    <th>Order#</th>
                    <th>Product Name</th>
                    <th>Customer</th>
                    <th>Email</th>
                    <th>Total</th>
                    <th>Date</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($data as $row): ?>
                <tr>
                    <td><?= $row['id'] ?? 'N/A' ?></td>
                    <td><?= htmlspecialchars($row['order_number'] ?? 'N/A') ?></td>
                    <td><strong style="color: blue;"><?= htmlspecialchars($row['product_name'] ?? 'NOT FOUND') ?></strong></td>
                    <td><?= htmlspecialchars(($row['customer_first_name'] ?? '') . ' ' . ($row['customer_last_name'] ?? '')) ?></td>
                    <td><?= htmlspecialchars($row['customer_email'] ?? '') ?></td>
                    <td>Rs. <?= number_format($row['total_price'] ?? 0, 2) ?></td>
                    <td><?= $row['created_at'] ?? '' ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        
        <!-- Raw Data Debug -->
        <div class="mt-4">
            <h4>Raw Data (First Record):</h4>
            <pre class="bg-light p-3"><?php 
                if (!empty($data)) {
                    print_r($data[0]); 
                }
            ?></pre>
        </div>
        <?php endif; ?>
    </div>
</body>
</html>
<?php
}

function printSingleInvoice($db, $order_number, $printerType = 'thermal') {
    $stmt = $db->prepare("SELECT * FROM orders WHERE order_number = ?");
    $stmt->bind_param('s', $order_number);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if (!$result || $result->num_rows == 0) {
        importSingleOrder($db, $order_number);
        $stmt->execute();
        $result = $stmt->get_result();
        if (!$result || $result->num_rows == 0) {
            die("Order not found: " . htmlspecialchars($order_number));
        }
    }
    
    $order = $result->fetch_assoc();
    $stmt->close();
    renderModernInvoice($db, [$order], $printerType);
}

function printInvoiceById($db, $order_id, $printerType = 'thermal') {
    $stmt = $db->prepare("SELECT * FROM orders WHERE order_id = ?");
    $stmt->bind_param('s', $order_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if (!$result || $result->num_rows == 0) {
        die("Order not found");
    }
    
    $order = $result->fetch_assoc();
    $stmt->close();
    renderModernInvoice($db, [$order], $printerType);
}

function printBulkInvoices($db, $orderNumbers, $printerType = 'thermal') {
    $placeholders = str_repeat('?,', count($orderNumbers) - 1) . '?';
    $stmt = $db->prepare("SELECT * FROM orders WHERE order_number IN ($placeholders) ORDER BY order_date DESC");
    $stmt->bind_param(str_repeat('s', count($orderNumbers)), ...$orderNumbers);
    $stmt->execute();
    $result = $stmt->get_result();
    
    $foundOrders = [];
    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $foundOrders[] = $row;
        }
    }
    $stmt->close();
    
    $missingOrders = array_diff($orderNumbers, array_column($foundOrders, 'order_number'));
    foreach ($missingOrders as $orderNumber) {
        importSingleOrder($db, $orderNumber);
        $stmt2 = $db->prepare("SELECT * FROM orders WHERE order_number = ?");
        $stmt2->bind_param('s', $orderNumber);
        $stmt2->execute();
        $result2 = $stmt2->get_result();
        if ($result2 && $result2->num_rows > 0) {
            $foundOrders[] = $result2->fetch_assoc();
        }
        $stmt2->close();
    }
    
    if (empty($foundOrders)) {
        die("No orders found");
    }
    
    renderModernInvoice($db, $foundOrders, $printerType, true);
}

function importSingleOrder($db, $order_number) {
    $stmt = $db->prepare("SELECT * FROM custom_orders WHERE order_number = ?");
    $stmt->bind_param('s', $order_number);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result && $result->num_rows > 0) {
        $row = $result->fetch_assoc();
        
        // Use direct INSERT with escaped values
        $orderId = $db->real_escape_string(uniqid());
        $orderNumberEsc = $db->real_escape_string($order_number);
        $totalPrice = floatval($row['total_price'] ?? 0);
        $productPrice = floatval($row['product_price'] ?? $totalPrice);
        $gstRate = 18.00;
        $subtotal = round($productPrice / (1 + $gstRate/100), 2);
        $gstAmount = round($productPrice - $subtotal, 2);
        
        $firstName = $db->real_escape_string(substr($row['customer_first_name'] ?? '', 0, 100));
        $lastName = $db->real_escape_string(substr($row['customer_last_name'] ?? '', 0, 100));
        $email = $db->real_escape_string(substr($row['customer_email'] ?? '', 0, 100));
        $phone = $db->real_escape_string(substr($row['phone_number'] ?? '', 0, 20));
        $shippingAddr = $db->real_escape_string($row['shipping_address'] ?? '');
        $billingAddr = $db->real_escape_string($row['billing_address'] ?? $shippingAddr);
        $orderDate = $db->real_escape_string($row['created_at'] ?? date('Y-m-d H:i:s'));
        
        // CRITICAL: Get product_name as string and escape it
        $productName = 'Product';
        if (isset($row['product_name']) && !empty($row['product_name'])) {
            $productName = $row['product_name'];
        }
        $productNameEsc = $db->real_escape_string($productName);
        
        $productQty = intval($row['product_quantity'] ?? 1);
        $productId = $db->real_escape_string($row['product_id'] ?? '');
        $variantId = $db->real_escape_string($row['variant_id'] ?? '');
        $shippingCost = floatval($row['shipping_price'] ?? 0.00);
        $orderNotes = $db->real_escape_string('Auto-imported');
        
        $sql = "INSERT INTO orders (
            order_id, order_number, customer_first_name, customer_last_name, 
            customer_email, phone_number, shipping_address, billing_address,
            product_id, variant_id, product_name, product_quantity, product_price,
            total_price, subtotal, shipping_cost, gst_amount, gst_rate, order_date, order_notes
        ) VALUES (
            '$orderId', '$orderNumberEsc', '$firstName', '$lastName',
            '$email', '$phone', '$shippingAddr', '$billingAddr',
            '$productId', '$variantId', '$productNameEsc', $productQty, $productPrice,
            $totalPrice, $subtotal, $shippingCost, $gstAmount, $gstRate, '$orderDate', '$orderNotes'
        )";
        
        if (!$db->query($sql)) {
            error_log("Import failed for order $order_number: " . $db->error);
        }
    }
    $stmt->close();
}

function renderModernInvoice($db, $orders, $printerType = 'thermal', $isBulk = false) {
    $invoiceCount = 0;
    ?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= $isBulk ? 'Bulk Invoices' : 'Invoice' ?> - <?= COMPANY_NAME ?></title>
<style>
<?= getModernInvoiceCSS($printerType) ?>
</style>
</head>
<body>
<?php foreach ($orders as $order): 
    $invoiceCount++;
    
    // Mark as printed
    $updateStmt = $db->prepare("UPDATE orders SET printed = 1 WHERE order_id = ?");
    $updateStmt->bind_param('s', $order['order_id']);
    $updateStmt->execute();
    $updateStmt->close();
    
    // CRITICAL FIX: Get product_name from custom_orders table
    $productName = 'Product';
    $productNameStmt = $db->prepare("SELECT product_name FROM custom_orders WHERE order_number = ? LIMIT 1");
    $productNameStmt->bind_param('s', $order['order_number']);
    $productNameStmt->execute();
    $productNameResult = $productNameStmt->get_result();
    if ($productNameResult && $productNameResult->num_rows > 0) {
        $productRow = $productNameResult->fetch_assoc();
        if (!empty($productRow['product_name'])) {
            $productName = $productRow['product_name'];
        }
    }
    $productNameStmt->close();
    
    // Prepare customer data
    $customerName = trim(($order['customer_first_name'] ?? '') . ' ' . ($order['customer_last_name'] ?? ''));
    if (empty($customerName)) $customerName = 'Customer';
    
    $shippingAddress = parseAddress($order['shipping_address'] ?? '');
    $billingAddress = parseAddress($order['billing_address'] ?? '');
    if (empty($billingAddress)) $billingAddress = $shippingAddress;
    
    // Calculate values
    $subtotal = floatval($order['subtotal'] ?? 0);
    $shippingCost = floatval($order['shipping_cost'] ?? 0);
    $gstAmount = floatval($order['gst_amount'] ?? 0);
    $gstRate = floatval($order['gst_rate'] ?? 18.00);
    $totalPrice = floatval($order['total_price'] ?? 0);
    $productPrice = floatval($order['product_price'] ?? 0);
    $productQty = intval($order['product_quantity'] ?? 1);
?>

<div class="invoice-page">
    
    <!-- Header -->
    <div class="invoice-header">
        <h1>Invoice</h1>
    </div>
    
    <!-- Invoice Info - 3 columns in single row -->
    <table class="info-table">
        <tr>
            <td><strong>Invoice Number:</strong> <?= $order['id'] ?? '1' ?></td>
            <td><strong>Order ID:</strong> <?= htmlspecialchars($order['order_number']) ?></td>
            <td><strong>Order Date:</strong> <?= date('d-m-Y', strtotime($order['order_date'])) ?></td>
        </tr>
    </table>
    
    <!-- From/To Addresses - Side by side -->
    <table class="address-table">
        <tr>
            <td>
                <strong>From:</strong>
                <?= COMPANY_NAME ?><br>
                <?= COMPANY_ADDRESS ?><br>
                Phone: <?= COMPANY_PHONE ?>
            </td>
            <td>
                <strong>To:</strong>
                <?= htmlspecialchars($customerName) ?><br>
                <?= nl2br(htmlspecialchars($shippingAddress)) ?>
                <?php if (!empty($order['phone_number'])): ?><br>
                Phone: <?= htmlspecialchars($order['phone_number']) ?>
                <?php endif; ?>
            </td>
        </tr>
    </table>
    
    <!-- Order Details Section -->
    <div class="section-title">Order Details</div>
    
    <table class="items-table">
        <thead>
            <tr>
                <th>Product</th>
                <th>Quantity</th>
                <th>Price</th>
                <th>Subtotal</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td><?= htmlspecialchars($productName) ?></td>
                <td><?= $productQty ?></td>
                <td>Rs. <?= number_format($productPrice, 2) ?></td>
                <td>Rs. <?= number_format($subtotal, 2) ?></td>
            </tr>
        </tbody>
    </table>
    
    <!-- Payment Summary Section -->
    <div class="section-title">Payment Summary</div>
    
    <table class="summary-table">
        <tr>
            <td>Subtotal:</td>
            <td>Rs. <?= number_format($subtotal, 2) ?></td>
        </tr>
        <tr>
            <td>Shipping:</td>
            <td>Rs. <?= number_format($shippingCost, 2) ?></td>
        </tr>
        <tr>
            <td>GST (<?= number_format($gstRate, 0) ?>%):</td>
            <td>Rs. <?= number_format($gstAmount, 2) ?></td>
        </tr>
        <tr class="total-row">
            <td>Total Amount:</td>
            <td>Rs. <?= number_format($totalPrice, 2) ?></td>
        </tr>
    </table>
    
    <!-- Footer -->
    <div class="footer-text">
        Thank you for your purchase! If you have any questions, contact us at <?= COMPANY_EMAIL ?>.
    </div>
</div>

<?php endforeach; ?>

<!-- Print/Close Buttons (Screen Only) -->
<div class="no-print">
    <button onclick="window.print()" class="print-btn">Print</button>
    <button onclick="window.close()" class="close-btn">Close</button>
</div>

<script>
// Auto-print on load
window.onload = function() { 
    setTimeout(function(){ window.print(); }, 500); 
};
</script>
</body>
</html>
<?php
    exit;
}

function downloadInvoice($db, $order_id, $printerType = 'thermal') {
    $stmt = $db->prepare("SELECT * FROM orders WHERE order_id = ?");
    $stmt->bind_param('s', $order_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if (!$result || $result->num_rows == 0) {
        die("Order not found");
    }
    
    $order = $result->fetch_assoc();
    $stmt->close();
    
    // Generate invoice HTML for download
    ob_start();
    renderDownloadInvoice($db, [$order], $printerType);
    $html = ob_get_clean();
    
    $filename = "invoice-" . ($order['order_number'] ?? $order['order_id']) . ".html";
    
    // Set headers for download
    header('Content-Type: text/html; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-cache');
    header('Pragma: no-cache');
    header('Expires: 0');
    
    echo $html;
    exit;
}

function renderDownloadInvoice($db, $orders, $printerType = 'thermal') {
    $invoiceCount = 0;
    
    ?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Invoice - <?= COMPANY_NAME ?></title>
<style>
<?= getModernInvoiceCSS($printerType) ?>
</style>
</head>
<body>
<?php foreach ($orders as $order): 
    $invoiceCount++;
    
    // Mark as printed
    $updateStmt = $db->prepare("UPDATE orders SET printed = 1 WHERE order_id = ?");
    $updateStmt->bind_param('s', $order['order_id']);
    $updateStmt->execute();
    $updateStmt->close();
    
    // CRITICAL FIX: Get product_name from custom_orders table
    $productName = 'Product';
    $productNameStmt = $db->prepare("SELECT product_name FROM custom_orders WHERE order_number = ? LIMIT 1");
    $productNameStmt->bind_param('s', $order['order_number']);
    $productNameStmt->execute();
    $productNameResult = $productNameStmt->get_result();
    if ($productNameResult && $productNameResult->num_rows > 0) {
        $productRow = $productNameResult->fetch_assoc();
        if (!empty($productRow['product_name'])) {
            $productName = $productRow['product_name'];
        }
    }
    $productNameStmt->close();
    
    // Prepare customer data
    $customerName = trim(($order['customer_first_name'] ?? '') . ' ' . ($order['customer_last_name'] ?? ''));
    if (empty($customerName)) $customerName = 'Customer';
    
    $shippingAddress = parseAddress($order['shipping_address'] ?? '');
    $billingAddress = parseAddress($order['billing_address'] ?? '');
    if (empty($billingAddress)) $billingAddress = $shippingAddress;
    
    // Calculate values
    $subtotal = floatval($order['subtotal'] ?? 0);
    $shippingCost = floatval($order['shipping_cost'] ?? 0);
    $gstAmount = floatval($order['gst_amount'] ?? 0);
    $gstRate = floatval($order['gst_rate'] ?? 18.00);
    $totalPrice = floatval($order['total_price'] ?? 0);
    $productPrice = floatval($order['product_price'] ?? 0);
    $productQty = intval($order['product_quantity'] ?? 1);
?>

<div class="invoice-page">
    
    <!-- Header -->
    <div class="invoice-header">
        <h1>Invoice</h1>
    </div>
    
    <!-- Invoice Info - 3 columns in single row -->
    <table class="info-table">
        <tr>
            <td><strong>Invoice Number:</strong> <?= $order['id'] ?? '1' ?></td>
            <td><strong>Order ID:</strong> <?= htmlspecialchars($order['order_number']) ?></td>
            <td><strong>Order Date:</strong> <?= date('d-m-Y', strtotime($order['order_date'])) ?></td>
        </tr>
    </table>
    
    <!-- From/To Addresses - Side by side -->
    <table class="address-table">
        <tr>
            <td>
                <strong>From:</strong>
                <?= COMPANY_NAME ?><br>
                <?= COMPANY_ADDRESS ?><br>
                Phone: <?= COMPANY_PHONE ?>
            </td>
            <td>
                <strong>To:</strong>
                <?= htmlspecialchars($customerName) ?><br>
                <?= nl2br(htmlspecialchars($shippingAddress)) ?>
                <?php if (!empty($order['phone_number'])): ?><br>
                Phone: <?= htmlspecialchars($order['phone_number']) ?>
                <?php endif; ?>
            </td>
        </tr>
    </table>
    
    <!-- Order Details Section -->
    <div class="section-title">Order Details</div>
    
    <table class="items-table">
        <thead>
            <tr>
                <th>Product</th>
                <th>Quantity</th>
                <th>Price</th>
                <th>Subtotal</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td><?= htmlspecialchars($productName) ?></td>
                <td><?= $productQty ?></td>
                <td>Rs. <?= number_format($productPrice, 2) ?></td>
                <td>Rs. <?= number_format($subtotal, 2) ?></td>
            </tr>
        </tbody>
    </table>
    
    <!-- Payment Summary Section -->
    <div class="section-title">Payment Summary</div>
    
    <table class="summary-table">
        <tr>
            <td>Subtotal:</td>
            <td>Rs. <?= number_format($subtotal, 2) ?></td>
        </tr>
        <tr>
            <td>Shipping:</td>
            <td>Rs. <?= number_format($shippingCost, 2) ?></td>
        </tr>
        <tr>
            <td>GST (<?= number_format($gstRate, 0) ?>%):</td>
            <td>Rs. <?= number_format($gstAmount, 2) ?></td>
        </tr>
        <tr class="total-row">
            <td>Total Amount:</td>
            <td>Rs. <?= number_format($totalPrice, 2) ?></td>
        </tr>
    </table>
    
    <!-- Footer -->
    <div class="footer-text">
        Thank you for your purchase! If you have any questions, contact us at <?= COMPANY_EMAIL ?>.
    </div>
</div>

<?php endforeach; ?>

<!-- Print/Close Buttons (Screen Only) -->
<div class="no-print">
    <button onclick="window.print()" class="print-btn">Print</button>
    <button onclick="window.close()" class="close-btn">Close</button>
</div>

<script>
// Auto-print on load
window.onload = function() { 
    setTimeout(function(){ window.print(); }, 500); 
};
</script>
</body>
</html>
<?php
}

function getModernInvoiceCSS($printerType) {
    $settings = PRINTER_SETTINGS[$printerType] ?? PRINTER_SETTINGS[DEFAULT_PRINTER_TYPE];
    
    // Determine if it's thermal or A4 format
    $isThermal = ($printerType === 'thermal');
    $pageWidth = $isThermal ? '80mm' : '210mm';
    $fontSize = $isThermal ? '8px' : '11px';
    $tableFontSize = $isThermal ? '7px' : '10px';
    $headerSize = $isThermal ? '16px' : '24px';
    
    return "
        * { 
            margin: 0; 
            padding: 0; 
            box-sizing: border-box; 
        }
        
        body { 
            font-family: Arial, sans-serif; 
            font-size: {$fontSize};
            line-height: 1.4;
            color: #000;
            background: #fff;
            padding: 0;
            margin: 0;
        }
        
        @page { 
            size: " . ($isThermal ? '80mm 297mm' : 'A4') . "; 
            margin: 10mm;
        }
        
        @media screen {
            body {
                padding: 20px;
                background: #f5f5f5;
            }
            
            .invoice-page {
                max-width: {$pageWidth};
                margin: 0 auto 20px;
                padding: 20px;
                background: #fff;
                box-shadow: 0 2px 8px rgba(0,0,0,0.1);
                border: 1px solid #ddd;
            }
        }
        
        @media print {
            body {
                padding: 0;
                margin: 0;
                background: #fff;
            }
            
            .invoice-page {
                width: 100%;
                max-width: 100%;
                margin: 0;
                padding: 15px;
                box-shadow: none;
                border: none;
                page-break-after: always;
            }
            
            .invoice-page:last-child {
                page-break-after: auto;
            }
            
            .no-print {
                display: none !important;
            }
        }
        
        .invoice-page {
            width: 100%;
        }
        
        /* Header */
        .invoice-header {
            text-align: center;
            margin-bottom: 20px;
            padding: 12px 0;
            border-bottom: 2px solid #000;
        }
        
        .invoice-header h1 {
            font-size: {$headerSize};
            font-weight: bold;
            margin: 0;
            text-transform: uppercase;
            letter-spacing: 2px;
        }
        
        /* Info Table - Single Row with 3 columns */
        .info-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
        }
        
        .info-table td {
            padding: 12px;
            border: 1px solid #000;
            text-align: left;
            font-size: {$tableFontSize};
            vertical-align: middle;
        }
        
        .info-table strong {
            font-weight: 600;
            display: block;
            margin-bottom: 3px;
        }
        
        /* Address Table - Two columns side by side */
        .address-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
        }
        
        .address-table td {
            padding: 15px;
            vertical-align: top;
            width: 50%;
            font-size: {$tableFontSize};
            line-height: 1.6;
        }
        
        .address-table strong {
            display: block;
            margin-bottom: 8px;
            font-weight: 600;
            font-size: " . ($isThermal ? '9px' : '11px') . ";
        }
        
        /* Section Title */
        .section-title {
            font-size: " . ($isThermal ? '10px' : '13px') . ";
            font-weight: bold;
            text-align: center;
            margin: 20px 0 12px;
            padding: 8px;
            background: #fff;
            border: none;
            text-transform: none;
        }
        
        /* Items Table */
        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
        }
        
        .items-table thead th {
            padding: 10px;
            border: 1px solid #000;
            text-align: left;
            font-weight: 600;
            font-size: {$tableFontSize};
            background: #fff;
        }
        
        .items-table tbody td {
            padding: 10px;
            border: 1px solid #000;
            text-align: left;
            font-size: {$tableFontSize};
        }
        
        .items-table th:nth-child(2),
        .items-table td:nth-child(2) {
            text-align: center;
            width: 15%;
        }
        
        .items-table th:nth-child(3),
        .items-table td:nth-child(3),
        .items-table th:nth-child(4),
        .items-table td:nth-child(4) {
            text-align: right;
            width: 22%;
        }
        
        /* Summary Table */
        .summary-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
        }
        
        .summary-table tr td {
            padding: 10px 12px;
            border: 1px solid #000;
            font-size: {$tableFontSize};
        }
        
        .summary-table tr td:first-child {
            background: #fff;
            font-weight: 600;
            width: 70%;
            text-align: left;
        }
        
        .summary-table tr td:last-child {
            text-align: right;
            width: 30%;
        }
        
        .summary-table .total-row td {
            background: #fff;
            font-weight: bold;
            font-size: " . ($isThermal ? '9px' : '11px') . ";
            padding: 12px;
        }
        
        /* Footer */
        .footer-text {
            text-align: center;
            margin-top: 20px;
            padding: 15px 0;
            font-size: " . ($isThermal ? '7px' : '9px') . ";
            border-top: 1px solid #000;
            line-height: 1.5;
        }
        
        /* Print Buttons */
        .no-print {
            text-align: center;
            margin: 30px 0;
            padding: 20px;
        }
        
        .no-print button {
            padding: 12px 30px;
            margin: 0 10px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            border: none;
            border-radius: 5px;
            transition: all 0.3s ease;
        }
        
        .print-btn {
            background: #007bff;
            color: white;
        }
        
        .print-btn:hover {
            background: #0056b3;
        }
        
        .close-btn {
            background: #6c757d;
            color: white;
        }
        
        .close-btn:hover {
            background: #545b62;
        }
    ";
}

function parseAddress($addressData) {
    if (empty($addressData)) return '';
    
    $decoded = json_decode($addressData, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
        $address = '';
        if (isset($decoded['address1'])) $address .= $decoded['address1'] . "\n";
        if (isset($decoded['address2']) && !empty($decoded['address2'])) $address .= $decoded['address2'] . "\n";
        if (isset($decoded['city'])) $address .= $decoded['city'];
        if (isset($decoded['province']) && !empty($decoded['province'])) $address .= ', ' . $decoded['province'];
        if (isset($decoded['zip'])) $address .= ' - ' . $decoded['zip'] . "\n";
        if (isset($decoded['country'])) $address .= $decoded['country'];
        return trim($address);
    }
    
    return $addressData;
}

if (isset($db)) {
    $db->close();
}
?>