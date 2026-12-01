<?php
/**
 * Sweet Choice - Admin Orders & Cash Payment Management
 * Track customer orders, search by Order Number, filter by Payment Status / Order Status,
 * confirm Dine-in Cash Payments at the counter ("Mark as Paid"), and inspect receipts.
 */

$adminTitle = 'Manage Orders & Cash Payments';
require_once __DIR__ . '/header.php';

ensureOrderPaymentColumns($pdo);

$viewId = isset($_GET['view']) && is_numeric($_GET['view']) ? (int)$_GET['view'] : 0;
$viewTab = trim($_GET['tab'] ?? 'all'); // all | pending_cash | paid
$filterStatus = trim($_GET['status'] ?? 'all');
$filterPaymentStatus = trim($_GET['payment_status'] ?? 'all'); // all | pending | paid
$searchOrder = trim($_GET['search'] ?? '');

// Sync tab shortcut with payment filters when tab is explicitly used
if ($viewTab === 'pending_cash' && $filterPaymentStatus === 'all') {
    $filterPaymentStatus = 'pending';
} elseif ($viewTab === 'paid' && $filterPaymentStatus === 'all') {
    $filterPaymentStatus = 'paid';
}

// Helper to build redirect URL preserving active filters
function buildOrdersReturnUrl(int $viewId, string $viewTab, string $filterStatus, string $filterPaymentStatus, string $searchOrder): string {
    $q = [];
    if ($viewId > 0) $q['view'] = $viewId;
    if ($viewTab !== 'all') $q['tab'] = $viewTab;
    if ($filterStatus !== 'all') $q['status'] = $filterStatus;
    if ($filterPaymentStatus !== 'all' && $viewTab === 'all') $q['payment_status'] = $filterPaymentStatus;
    if ($searchOrder !== '') $q['search'] = $searchOrder;
    return 'orders.php' . (!empty($q) ? '?' . http_build_query($q) : '');
}

// Handle POST Actions (strictly restricted to authenticated admin/staff + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!isAdmin()) {
        http_response_code(403);
        exit('Forbidden: Authorized staff only.');
    }

    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('danger', 'Security token expired. Please refresh and try again.');
        header('Location: ' . buildOrdersReturnUrl($viewId, $viewTab, $filterStatus, $filterPaymentStatus, $searchOrder));
        exit;
    }

    $postAction = $_POST['action'];

    // 1. Order Fulfillment Status Update
    if ($postAction === 'update_order_status') {
        $orderId = (int)($_POST['order_id'] ?? 0);
        $newStatus = $_POST['status'] ?? '';
        $valid = ['Order Received', 'Preparing', 'Ready for Pickup', 'Out for Delivery', 'Completed', 'Delivered', 'Cancelled'];

        if ($orderId > 0 && in_array($newStatus, $valid, true)) {
            $upd = $pdo->prepare("UPDATE orders SET status = ?, updated_at = NOW() WHERE id = ?");
            $upd->execute([$newStatus, $orderId]);
            setFlash('success', "Order #{$orderId} status changed to '{$newStatus}'.");
        }
        header('Location: ' . buildOrdersReturnUrl($viewId, $viewTab, $filterStatus, $filterPaymentStatus, $searchOrder));
        exit;
    }

    // 2. Staff Cash Payment Confirmation ("Mark as Paid")
    if ($postAction === 'mark_cash_paid') {
        $orderId = (int)($_POST['order_id'] ?? 0);
        $staffId = (int)($_SESSION['user_id'] ?? 0);

        if ($orderId > 0 && $staffId > 0) {
            $checkStmt = $pdo->prepare("SELECT id, order_number, payment_method, payment_status, grand_total FROM orders WHERE id = ? LIMIT 1");
            $checkStmt->execute([$orderId]);
            $target = $checkStmt->fetch();

            if (!$target) {
                setFlash('danger', 'Order not found.');
            } elseif (strtolower((string)$target['payment_method']) !== 'cash') {
                setFlash('warning', "Order {$target['order_number']} is not a Cash payment order.");
            } elseif (strtolower((string)$target['payment_status']) === 'paid') {
                setFlash('info', "Order {$target['order_number']} is already marked as Paid.");
            } else {
                // Atomic update: strictly updates pending cash order, records exact timestamp & confirming staff member
                $upd = $pdo->prepare("
                    UPDATE orders
                    SET payment_status = 'paid',
                        paid_at = NOW(),
                        payment_confirmed_by = ?,
                        updated_at = NOW()
                    WHERE id = ?
                      AND payment_method = 'cash'
                      AND payment_status = 'pending'
                ");
                $upd->execute([$staffId, $orderId]);

                if ($upd->rowCount() === 1) {
                    setFlash(
                        'success',
                        "Cash payment confirmed for Order {$target['order_number']} (" . formatPrice((int)$target['grand_total']) . "). Payment status updated to PAID and customer receipt updated automatically."
                    );
                } else {
                    setFlash('info', "Order {$target['order_number']} could not be updated (it may already be paid).");
                }
            }
        }
        $returnToView = !empty($_POST['return_to_view']) ? (int)$_POST['return_to_view'] : $viewId;
        header('Location: ' . buildOrdersReturnUrl($returnToView, $viewTab, $filterStatus, $filterPaymentStatus, $searchOrder));
        exit;
    }
}

// Summary counts for Cash Payment Management tabs
$pendingCashCount = (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE payment_method = 'cash' AND payment_status = 'pending' AND status != 'Cancelled'")->fetchColumn();
$pendingCashAmount = (int)$pdo->query("SELECT COALESCE(SUM(grand_total), 0) FROM orders WHERE payment_method = 'cash' AND payment_status = 'pending' AND status != 'Cancelled'")->fetchColumn();
$paidOrdersCount = (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE payment_status = 'paid'")->fetchColumn();
$allOrdersCount = (int)$pdo->query("SELECT COUNT(*) FROM orders")->fetchColumn();

// If viewing a specific order
$selectedOrder = null;
$selectedItems = [];
if ($viewId > 0) {
    $stmt = $pdo->prepare("
        SELECT o.*, staff.name AS confirmed_by_name
        FROM orders o
        LEFT JOIN users staff ON o.payment_confirmed_by = staff.id
        WHERE o.id = ?
        LIMIT 1
    ");
    $stmt->execute([$viewId]);
    $selectedOrder = $stmt->fetch();

    if ($selectedOrder) {
        $itemStmt = $pdo->prepare("SELECT oi.*, p.image FROM order_items oi LEFT JOIN products p ON oi.product_id = p.id WHERE oi.order_id = ? ORDER BY oi.id ASC");
        $itemStmt->execute([$viewId]);
        $selectedItems = $itemStmt->fetchAll();
    }
}

// Build filtered orders list query
$sql = "
    SELECT o.*, staff.name AS confirmed_by_name
    FROM orders o
    LEFT JOIN users staff ON o.payment_confirmed_by = staff.id
    WHERE 1=1
";
$params = [];

if ($viewTab === 'pending_cash') {
    $sql .= " AND o.payment_method = 'cash' AND o.payment_status = 'pending'";
} elseif ($viewTab === 'paid') {
    $sql .= " AND o.payment_status = 'paid'";
} elseif (in_array($filterPaymentStatus, ['pending', 'paid'], true)) {
    $sql .= " AND o.payment_status = ?";
    $params[] = $filterPaymentStatus;
}

if ($filterStatus !== 'all') {
    $sql .= " AND o.status = ?";
    $params[] = $filterStatus;
}

if ($searchOrder !== '') {
    $sql .= " AND (o.order_number LIKE ? OR o.customer_name LIKE ?)";
    $like = '%' . $searchOrder . '%';
    $params[] = $like;
    $params[] = $like;
}

$sql .= " ORDER BY (CASE WHEN o.payment_method = 'cash' AND o.payment_status = 'pending' THEN 0 ELSE 1 END) ASC, o.id DESC";

$ordersStmt = $pdo->prepare($sql);
$ordersStmt->execute($params);
$orders = $ordersStmt->fetchAll();
?>

<?php if ($selectedOrder):
    $fType = $selectedOrder['fulfillment_type'];
    $isDelivery = ($fType === 'delivery');
    $isDineIn = ($fType === 'dine_in');
    $selIsPaid = (strtolower((string)$selectedOrder['payment_status']) === 'paid');
    $selIsCash = (strtolower((string)$selectedOrder['payment_method']) === 'cash');
    $selPaidAt = !empty($selectedOrder['paid_at']) ? date('Y/m/d H:i', strtotime($selectedOrder['paid_at'])) : null;
    $selConfirmedBy = trim((string)($selectedOrder['confirmed_by_name'] ?? ''));
    $selPairingDisc = (int)($selectedOrder['pairing_discount_total'] ?? 0);
    $selGameDisc = (int)($selectedOrder['game_discount_total'] ?? 0);
    $selEligibleSub = (int)$selectedOrder['subtotal'] + $selPairingDisc;
?>
    <!-- Detailed Order & Cash Payment Verification View -->
    <div class="admin-card" style="max-width:940px; margin:0 auto 30px auto;">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:20px; padding-bottom:14px; border-bottom:1px solid var(--color-border);">
            <div>
                <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                    <h2 style="font-size:1.45rem; margin:0;">Order #<?= e($selectedOrder['order_number']); ?></h2>
                    <?= renderPaymentStatusBadge($selectedOrder['payment_status']); ?>
                    <?= renderOrderStatusBadge($selectedOrder['status']); ?>
                </div>
                <div style="font-size:0.85rem; color:var(--color-secondary-text); margin-top:4px;">
                    Placed on <?= date('Y/m/d H:i', strtotime($selectedOrder['created_at'])); ?>
                </div>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <a href="../public/order-confirmation.php?order=<?= urlencode($selectedOrder['order_number']); ?>" target="_blank" class="btn btn-secondary btn-sm">
                    <?= $selIsPaid ? 'Official Receipt' : 'Order Confirmation'; ?>
                </a>
                <a href="../public/receipt-pdf.php?order=<?= urlencode($selectedOrder['order_number']); ?>" class="btn btn-secondary btn-sm">
                    <?= $selIsPaid ? 'Download Receipt PDF' : 'Download Confirmation PDF'; ?>
                </a>
                <a href="<?= e(buildOrdersReturnUrl(0, $viewTab, $filterStatus, $filterPaymentStatus, $searchOrder)); ?>" class="btn btn-secondary btn-sm">&larr; Back to Orders List</a>
            </div>
        </div>

        <!-- Staff Cash Payment Verification Box -->
        <?php if ($selIsCash && !$selIsPaid): ?>
            <div style="background:#FFF9EE; border:1px solid #E8C68E; border-left:4px solid #B88235; border-radius:var(--radius-sm); padding:18px 22px; margin-bottom:20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px;">
                <div>
                    <div style="font-size:0.88rem; font-weight:800; color:#8A5616; letter-spacing:0.05em; margin-bottom:4px;">
                        COUNTER CASH PAYMENT VERIFICATION &mdash; PAYMENT PENDING
                    </div>
                    <p style="margin:0; font-size:0.92rem; color:var(--color-text-primary);">
                        Verify the ordered items and collect exact cash amount <strong><?= formatPrice($selectedOrder['grand_total']); ?></strong> at the counter before confirming.
                    </p>
                </div>
                <form action="<?= e(buildOrdersReturnUrl($selectedOrder['id'], $viewTab, $filterStatus, $filterPaymentStatus, $searchOrder)); ?>" method="POST" style="margin:0;"
                      onsubmit="return confirm('Confirm exact cash payment of <?= e(formatPrice($selectedOrder['grand_total'])); ?> received for Order <?= e($selectedOrder['order_number']); ?>? This will immediately mark the order as PAID.');">
                    <input type="hidden" name="action" value="mark_cash_paid">
                    <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
                    <input type="hidden" name="order_id" value="<?= $selectedOrder['id']; ?>">
                    <input type="hidden" name="return_to_view" value="<?= $selectedOrder['id']; ?>">
                    <button type="submit" class="btn btn-primary" style="background:#2E7D32; border-color:#2E7D32; font-weight:700;">
                        Mark as Paid
                    </button>
                </form>
            </div>
        <?php elseif ($selIsPaid): ?>
            <div style="background:#F1FAF0; border:1px solid #B8E4AE; border-left:4px solid #2E7D32; border-radius:var(--radius-sm); padding:14px 20px; margin-bottom:20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                <div>
                    <div style="font-size:0.86rem; font-weight:800; color:#265B1D; letter-spacing:0.05em;">
                        PAYMENT COMPLETED &mdash; PAID
                    </div>
                    <div style="font-size:0.86rem; color:#2B5E23; margin-top:3px;">
                        Confirmed at: <strong><?= e($selPaidAt ?: date('Y/m/d H:i', strtotime($selectedOrder['created_at']))); ?></strong>
                        <?php if ($selConfirmedBy !== ''): ?>
                            &bull; Confirmed by staff: <strong><?= e($selConfirmedBy); ?></strong>
                        <?php endif; ?>
                    </div>
                </div>
                <div style="font-size:1.15rem; font-weight:700; color:#265B1D;">
                    <?= formatPrice($selectedOrder['grand_total']); ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- Order Fulfillment Status Update Form -->
        <div style="background:#FAF6F7; border:1px solid var(--color-dusty-rose); border-radius:var(--radius-sm); padding:14px 20px; margin-bottom:24px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px;">
            <div style="display:flex; align-items:center; gap:12px;">
                <strong>Order Status:</strong>
                <?= renderOrderStatusBadge($selectedOrder['status']); ?>
            </div>
            <form action="<?= e(buildOrdersReturnUrl($selectedOrder['id'], $viewTab, $filterStatus, $filterPaymentStatus, $searchOrder)); ?>" method="POST" style="display:flex; align-items:center; gap:10px; margin:0;">
                <input type="hidden" name="action" value="update_order_status">
                <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
                <input type="hidden" name="order_id" value="<?= $selectedOrder['id']; ?>">
                <select name="status" class="form-control" style="width:auto;">
                    <?php
                    $allStatuses = ['Order Received', 'Preparing', 'Ready for Pickup', 'Out for Delivery', 'Completed', 'Delivered', 'Cancelled'];
                    foreach ($allStatuses as $st): ?>
                        <option value="<?= $st; ?>" <?= $selectedOrder['status'] === $st ? 'selected' : ''; ?>><?= $st; ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-primary btn-sm">Update Status</button>
            </form>
        </div>

        <!-- Customer & Fulfillment Breakdown -->
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:24px; margin-bottom:24px; font-size:0.95rem;">
            <div style="background:#FFFDFD; border:1px solid var(--color-border); padding:16px; border-radius:var(--radius-sm);">
                <h4 style="color:var(--color-deep-plum); margin-bottom:10px;">Customer &amp; Payment Details</h4>
                <p><strong>Name:</strong> <?= e($selectedOrder['customer_name']); ?></p>
                <p><strong>Email:</strong> <?= e($selectedOrder['customer_email']); ?></p>
                <p><strong>Phone:</strong> <?= e($selectedOrder['customer_phone']); ?></p>
                <p><strong>Payment Method:</strong> <?= e(formatPaymentMethodLabel($selectedOrder['payment_method'], $selectedOrder['payment_provider'] ?? null)); ?></p>
                <p><strong>Payment Status:</strong> <?= renderPaymentStatusBadge($selectedOrder['payment_status']); ?></p>
                <?php if ($selIsPaid && $selPaidAt): ?>
                    <p><strong>Paid At:</strong> <?= e($selPaidAt); ?></p>
                <?php endif; ?>
                <?php if ($selConfirmedBy !== ''): ?>
                    <p><strong>Confirmed By:</strong> <?= e($selConfirmedBy); ?></p>
                <?php endif; ?>
            </div>

            <div style="background:#FFFDFD; border:1px solid var(--color-border); padding:16px; border-radius:var(--radius-sm);">
                <h4 style="color:var(--color-deep-plum); margin-bottom:10px;">
                    <?= $isDelivery ? 'Delivery Details' : ($isDineIn ? 'Dine-in (店内) Details' : 'Store Pickup Details'); ?>
                </h4>
                <p><strong>Fulfillment Method:</strong> <?= e(formatFulfillmentLabel($fType)); ?></p>
                <?php if ($isDineIn): ?>
                    <p><strong>Location:</strong> Ginza Boutique Café (In-store dining)</p>
                <?php else: ?>
                    <p>
                        <strong>Scheduled Date &amp; Time:</strong><br>
                        <?= e($isDelivery ? $selectedOrder['delivery_date'] . ' @ ' . $selectedOrder['delivery_time'] : $selectedOrder['pickup_date'] . ' @ ' . $selectedOrder['pickup_time']); ?>
                    </p>
                <?php endif; ?>
                <?php if ($isDelivery): ?>
                    <p><strong>Address:</strong> <?= e($selectedOrder['address']); ?> <?= e($selectedOrder['apartment']); ?> (〒<?= e($selectedOrder['postal_code']); ?>)</p>
                    <p><strong>Distance Tier:</strong> <?= $selectedOrder['distance_km']; ?> km</p>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!empty($selectedOrder['notes'])): ?>
            <div style="background:#FFF9F6; border-left:3px solid var(--color-warning); padding:12px; border-radius:var(--radius-sm); margin-bottom:24px; font-size:0.9rem;">
                <strong>Special Notes:</strong> <?= e($selectedOrder['notes']); ?>
            </div>
        <?php endif; ?>

        <!-- Items Table -->
        <table class="admin-table" style="margin-bottom:20px;">
            <thead>
                <tr>
                    <th>Item</th>
                    <th style="text-align:center;">Qty</th>
                    <th style="text-align:right;">Unit Price (JPY)</th>
                    <th style="text-align:right;">Line Total</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($selectedItems as $item): ?>
                    <tr>
                        <td>
                            <strong><?= e($item['product_name']); ?></strong>
                            <?php if (!empty($item['discount_amount']) && (int)$item['discount_amount'] > 0): ?>
                                <span class="badge" style="background:#FFE6EB; color:#C44569; font-size:0.75rem; padding:2px 6px; margin-left:4px;">
                                    Pairing Discount (-<?= formatPrice($item['discount_amount']); ?>)
                                </span>
                            <?php endif; ?>
                            <?php if (!empty($item['customization_summary'])): ?>
                                <div style="font-size:0.8rem; color:var(--color-secondary-text); margin-top:2px;">
                                    <?= e($item['customization_summary']); ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:center;"><?= (int)$item['quantity']; ?></td>
                        <td style="text-align:right;">
                            <?php if (!empty($item['original_price']) && (int)$item['original_price'] > (int)$item['price']): ?>
                                <span style="text-decoration:line-through; font-size:0.8rem; color:var(--color-secondary-text); margin-right:4px;">
                                    <?= formatPrice($item['original_price']); ?>
                                </span>
                            <?php endif; ?>
                            <?= formatPrice((int)$item['price'] + (int)$item['customization_price']); ?>
                        </td>
                        <td style="text-align:right; font-weight:700; color:var(--color-deep-plum);"><?= formatPrice($item['subtotal']); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <!-- Totals Summary -->
        <div style="max-width:340px; margin-left:auto; font-size:0.95rem;">
            <div class="summary-row">
                <span>Product Subtotal:</span>
                <span><?= formatPrice($selEligibleSub); ?></span>
            </div>
            <?php if ($selPairingDisc > 0): ?>
                <div class="summary-row" style="color:#2E7D32; font-weight:600;">
                    <span>Pairing Bundle Discount:</span>
                    <span>-<?= formatPrice($selPairingDisc); ?></span>
                </div>
            <?php endif; ?>
            <?php if ($selGameDisc > 0): ?>
                <div class="summary-row" style="color:#2E7D32; font-weight:600;">
                    <span>Mini-Game Discount:</span>
                    <span>-<?= formatPrice($selGameDisc); ?></span>
                </div>
            <?php endif; ?>
            <?php if ((int)$selectedOrder['customization_total'] > 0): ?>
                <div class="summary-row">
                    <span>Customization Total:</span>
                    <span><?= formatPrice($selectedOrder['customization_total']); ?></span>
                </div>
            <?php endif; ?>
            <?php if ((int)$selectedOrder['service_fee'] > 0): ?>
                <div class="summary-row">
                    <span>Service Fee:</span>
                    <span><?= formatPrice($selectedOrder['service_fee']); ?></span>
                </div>
            <?php endif; ?>
            <?php if ((int)$selectedOrder['delivery_fee'] > 0): ?>
                <div class="summary-row">
                    <span>Delivery Fee:</span>
                    <span><?= formatPrice($selectedOrder['delivery_fee']); ?></span>
                </div>
            <?php endif; ?>
            <div class="summary-row grand-total-row">
                <span>Total Amount:</span>
                <span><?= formatPrice($selectedOrder['grand_total']); ?></span>
            </div>
        </div>
    </div>
<?php endif; ?>

<!-- Cash Payment & Order Management Overview -->
<div class="admin-card">
    <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:18px; flex-wrap:wrap; gap:14px;">
        <div>
            <h2 style="font-size:1.45rem; margin:0 0 4px 0;">Order &amp; Cash Payment Management (<?= count($orders); ?>)</h2>
            <p style="font-size:0.86rem; color:var(--color-secondary-text); margin:0;">
                Search by Order Number, filter by Payment Status, and confirm Dine-in Cash Payments at the counter.
            </p>
        </div>

        <!-- Primary Cash Payment View Tabs -->
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <a href="orders.php?tab=all" class="btn btn-sm <?= $viewTab === 'all' && $filterPaymentStatus === 'all' ? 'btn-primary' : 'btn-cream'; ?>">
                All Orders (<?= $allOrdersCount; ?>)
            </a>
            <a href="orders.php?tab=pending_cash" class="btn btn-sm <?= $viewTab === 'pending_cash' ? 'btn-primary' : 'btn-cream'; ?>"
               style="<?= $viewTab !== 'pending_cash' && $pendingCashCount > 0 ? 'border-color:#D9A75E; color:#8A5616; background:#FFF8EB;' : ''; ?>">
                Pending Cash Orders (<?= $pendingCashCount; ?>)
                <?php if ($pendingCashAmount > 0): ?>
                    &middot; <?= formatPrice($pendingCashAmount); ?>
                <?php endif; ?>
            </a>
            <a href="orders.php?tab=paid" class="btn btn-sm <?= $viewTab === 'paid' ? 'btn-primary' : 'btn-cream'; ?>">
                Paid Orders (<?= $paidOrdersCount; ?>)
            </a>
        </div>
    </div>

    <!-- Search by Order Number + Payment Status & Order Status Filters -->
    <form method="GET" action="orders.php" style="display:flex; flex-wrap:wrap; gap:10px; align-items:center; background:#FAF6F0; border:1px solid var(--color-border); border-radius:var(--radius-sm); padding:14px 16px; margin-bottom:20px;">
        <div style="flex:1 1 240px;">
            <input type="text"
                   name="search"
                   value="<?= e($searchOrder); ?>"
                   placeholder="Search by Order Number (e.g. SWC-20261201-...) or Customer Name"
                   class="form-control"
                   style="font-size:0.88rem;">
        </div>

        <select name="payment_status" class="form-control" style="width:auto; font-size:0.86rem;">
            <option value="all" <?= $filterPaymentStatus === 'all' ? 'selected' : ''; ?>>All Payment Statuses</option>
            <option value="pending" <?= $filterPaymentStatus === 'pending' ? 'selected' : ''; ?>>Payment Pending</option>
            <option value="paid" <?= $filterPaymentStatus === 'paid' ? 'selected' : ''; ?>>Paid</option>
        </select>

        <select name="status" class="form-control" style="width:auto; font-size:0.86rem;">
            <option value="all" <?= $filterStatus === 'all' ? 'selected' : ''; ?>>All Order Statuses</option>
            <?php
            $statuses = ['Order Received', 'Preparing', 'Ready for Pickup', 'Out for Delivery', 'Completed', 'Delivered', 'Cancelled'];
            foreach ($statuses as $stVal): ?>
                <option value="<?= e($stVal); ?>" <?= $filterStatus === $stVal ? 'selected' : ''; ?>><?= e($stVal); ?></option>
            <?php endforeach; ?>
        </select>

        <button type="submit" class="btn btn-primary btn-sm">Search / Filter</button>

        <?php if ($searchOrder !== '' || $filterPaymentStatus !== 'all' || $filterStatus !== 'all' || $viewTab !== 'all'): ?>
            <a href="orders.php" class="btn btn-secondary btn-sm">Reset</a>
        <?php endif; ?>
    </form>

    <div style="overflow-x:auto;">
        <table class="admin-table">
            <thead>
                <tr>
                    <th>Order #</th>
                    <th>Order Date</th>
                    <th>Customer</th>
                    <th>Fulfillment</th>
                    <th>Payment Method</th>
                    <th>Total Amount</th>
                    <th>Payment Status</th>
                    <th>Order Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($orders)): ?>
                    <tr>
                        <td colspan="9" style="text-align:center; color:var(--color-secondary-text); padding:26px;">
                            No orders match the current search or filter criteria.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($orders as $ord):
                        $fType = $ord['fulfillment_type'];
                        $sched = match($fType) {
                            'delivery' => trim(($ord['delivery_date'] ?? '') . ' ' . ($ord['delivery_time'] ?? '')),
                            'pickup' => trim(($ord['pickup_date'] ?? '') . ' ' . ($ord['pickup_time'] ?? '')),
                            default => 'In-store',
                        };
                        $rowIsCashPending = (strtolower((string)$ord['payment_method']) === 'cash' && strtolower((string)$ord['payment_status']) === 'pending');
                        $rowPaidAt = !empty($ord['paid_at']) ? date('Y/m/d H:i', strtotime($ord['paid_at'])) : null;
                    ?>
                        <tr style="<?= $rowIsCashPending ? 'background:#FFFBF3;' : ''; ?>">
                            <td>
                                <strong><a href="<?= e(buildOrdersReturnUrl((int)$ord['id'], $viewTab, $filterStatus, $filterPaymentStatus, $searchOrder)); ?>"><?= e($ord['order_number']); ?></a></strong>
                            </td>
                            <td style="white-space:nowrap;"><?= date('Y/m/d H:i', strtotime($ord['created_at'])); ?></td>
                            <td>
                                <div><?= e($ord['customer_name']); ?></div>
                                <div style="font-size:0.75rem; color:var(--color-secondary-text);"><?= e($ord['customer_phone']); ?></div>
                            </td>
                            <td>
                                <span class="badge <?= $fType === 'delivery' ? 'badge-limited' : 'badge-available'; ?>">
                                    <?= e(formatFulfillmentLabel($fType)); ?>
                                </span>
                                <div style="font-size:0.75rem; color:var(--color-secondary-text); margin-top:2px;"><?= e($sched); ?></div>
                            </td>
                            <td>
                                <strong><?= e(formatPaymentMethodLabel($ord['payment_method'], $ord['payment_provider'] ?? null)); ?></strong>
                            </td>
                            <td style="font-weight:700; color:var(--color-deep-plum); white-space:nowrap;">
                                <?= formatPrice($ord['grand_total']); ?>
                            </td>
                            <td>
                                <?= renderPaymentStatusBadge($ord['payment_status'] ?? 'pending'); ?>
                                <?php if (strtolower((string)$ord['payment_status']) === 'paid' && $rowPaidAt): ?>
                                    <div style="font-size:0.72rem; color:#2E7D32; margin-top:3px; white-space:nowrap;">
                                        <?= e($rowPaidAt); ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td><?= renderOrderStatusBadge($ord['status']); ?></td>
                            <td style="white-space:nowrap;">
                                <div style="display:flex; gap:6px; align-items:center;">
                                    <a href="<?= e(buildOrdersReturnUrl((int)$ord['id'], $viewTab, $filterStatus, $filterPaymentStatus, $searchOrder)); ?>" class="btn btn-secondary btn-sm" style="padding:4px 10px; font-size:0.75rem;">
                                        Details
                                    </a>
                                    <?php if ($rowIsCashPending): ?>
                                        <form action="<?= e(buildOrdersReturnUrl(0, $viewTab, $filterStatus, $filterPaymentStatus, $searchOrder)); ?>" method="POST" style="margin:0; display:inline;"
                                              onsubmit="return confirm('Confirm exact cash payment of <?= e(formatPrice($ord['grand_total'])); ?> received for Order <?= e($ord['order_number']); ?>?');">
                                            <input type="hidden" name="action" value="mark_cash_paid">
                                            <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
                                            <input type="hidden" name="order_id" value="<?= $ord['id']; ?>">
                                            <button type="submit" class="btn btn-primary btn-sm" style="padding:4px 10px; font-size:0.75rem; background:#2E7D32; border-color:#2E7D32;">
                                                Mark as Paid
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
