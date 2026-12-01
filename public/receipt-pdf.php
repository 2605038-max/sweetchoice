<?php
/**
 * Sweet Choice - Customer Receipt PDF Download Endpoint
 * Enforces strict order ownership / staff authorization, reads the LIVE payment status from MySQL,
 * and streams a genuine Sweet Choice Ginza PDF receipt reflecting Pending or Paid status.
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/receipt_pdf.php';

$pdo = getDB();
ensureOrderPaymentColumns($pdo);

$orderNumber = trim($_GET['order'] ?? '');
if ($orderNumber === '') {
    http_response_code(400);
    exit('Order number is required.');
}

$orderStmt = $pdo->prepare("
    SELECT o.*,
           u.name AS account_name,
           u.email AS account_email,
           u.phone AS account_phone,
           u.role AS account_role,
           staff.name AS confirmed_by_name
    FROM orders o
    LEFT JOIN users u ON o.user_id = u.id
    LEFT JOIN users staff ON o.payment_confirmed_by = staff.id
    WHERE o.order_number = ?
    LIMIT 1
");
$orderStmt->execute([$orderNumber]);
$order = $orderStmt->fetch();

if (!$order) {
    http_response_code(404);
    exit('Order not found.');
}

// Ensure actual customer fields are used (never substituting an admin profile)
$isCustomerAccount = (($order['account_role'] ?? '') !== 'admin');
if (trim((string)($order['customer_name'] ?? '')) === '' && $isCustomerAccount) {
    $order['customer_name'] = $order['account_name'] ?? '';
}
if (trim((string)($order['customer_email'] ?? '')) === '' && $isCustomerAccount) {
    $order['customer_email'] = $order['account_email'] ?? '';
}
if (trim((string)($order['customer_phone'] ?? '')) === '' && $isCustomerAccount) {
    $order['customer_phone'] = $order['account_phone'] ?? '';
}

// Strict authorization check: only order owner, verified session/lookup, or authorized staff/admin
if (!canAccessOrderReceipt($order)) {
    http_response_code(403);
    setFlash('info', __('order_access_denied', 'Please log in to view this order receipt.'));
    $_SESSION['intended_redirect'] = 'order-confirmation.php?order=' . urlencode($orderNumber);
    header('Location: login.php');
    exit;
}

$itemsStmt = $pdo->prepare("
    SELECT oi.*, p.name_en AS prod_name_en, p.name_ja AS prod_name_ja
    FROM order_items oi
    LEFT JOIN products p ON oi.product_id = p.id
    WHERE oi.order_id = ?
    ORDER BY oi.id ASC
");
$itemsStmt->execute([$order['id']]);
$items = $itemsStmt->fetchAll();

$shopMeta = [
    'address' => getShopSetting($pdo, 'shop_address', 'Ginza 4-2-11, Chuo-ku, Tokyo 104-0061, Japan'),
    'phone'   => getShopSetting($pdo, 'shop_phone', '+81 3-5555-0199'),
    'hours'   => getShopSetting($pdo, 'business_hours_display', 'Mon - Sun: 10:00 AM - 8:00 PM'),
];

$generator = new SweetChoiceReceiptPDF();
$pdfBytes = $generator->render($order, $items, $shopMeta);

$isPaid = (strtolower((string)($order['payment_status'] ?? 'pending')) === 'paid');
$filePrefix = $isPaid ? 'SweetChoice-Receipt-' : 'SweetChoice-OrderConfirmation-';
$safeFilename = $filePrefix . preg_replace('/[^A-Za-z0-9\-_]/', '', $orderNumber) . '.pdf';

// Clear any output buffer from db.php before streaming raw PDF bytes
while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
header('Content-Length: ' . strlen($pdfBytes));
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
echo $pdfBytes;
exit;
