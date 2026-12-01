<?php
/**
 * Sweet Choice - Admin Dashboard Overview
 */

$adminTitle = 'Dashboard Overview';
require_once __DIR__ . '/header.php';

ensureOrderPaymentColumns($pdo);

// Quick POST actions (strictly authorized staff + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!isAdmin()) {
        http_response_code(403);
        exit('Forbidden: Authorized staff only.');
    }

    if (verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $postAction = $_POST['action'];

        if ($postAction === 'quick_status_update') {
            $orderId = (int)($_POST['order_id'] ?? 0);
            $newStatus = $_POST['status'] ?? '';
            $validStatuses = ['Order Received', 'Preparing', 'Ready for Pickup', 'Out for Delivery', 'Completed', 'Delivered', 'Cancelled'];

            if (in_array($newStatus, $validStatuses, true)) {
                $upd = $pdo->prepare("UPDATE orders SET status = ?, updated_at = NOW() WHERE id = ?");
                $upd->execute([$newStatus, $orderId]);
                setFlash('success', "Order #{$orderId} status updated to: {$newStatus}");
            }
        } elseif ($postAction === 'mark_cash_paid') {
            $orderId = (int)($_POST['order_id'] ?? 0);
            $staffId = (int)($_SESSION['user_id'] ?? 0);
            if ($orderId > 0 && $staffId > 0) {
                $chk = $pdo->prepare("SELECT order_number, grand_total FROM orders WHERE id = ? AND payment_method = 'cash' AND payment_status = 'pending' LIMIT 1");
                $chk->execute([$orderId]);
                $ordRow = $chk->fetch();
                if ($ordRow) {
                    $upd = $pdo->prepare("
                        UPDATE orders
                        SET payment_status = 'paid',
                            paid_at = NOW(),
                            payment_confirmed_by = ?,
                            updated_at = NOW()
                        WHERE id = ? AND payment_method = 'cash' AND payment_status = 'pending'
                    ");
                    $upd->execute([$staffId, $orderId]);
                    if ($upd->rowCount() === 1) {
                        setFlash('success', "Cash payment confirmed for Order {$ordRow['order_number']} (" . formatPrice((int)$ordRow['grand_total']) . "). Status updated to PAID.");
                    }
                }
            }
        }
    }
    header("Location: index.php");
    exit;
}

// Compute Dashboard Stats
$totalRevenue = (int)$pdo->query("SELECT COALESCE(SUM(grand_total), 0) FROM orders WHERE payment_status = 'paid' AND status NOT IN ('Cancelled')")->fetchColumn();
$pendingCashCount = (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE payment_method = 'cash' AND payment_status = 'pending' AND status NOT IN ('Cancelled')")->fetchColumn();
$pendingCashTotal = (int)$pdo->query("SELECT COALESCE(SUM(grand_total), 0) FROM orders WHERE payment_method = 'cash' AND payment_status = 'pending' AND status NOT IN ('Cancelled')")->fetchColumn();
$totalOrders = (int)$pdo->query("SELECT COUNT(*) FROM orders")->fetchColumn();
$totalProducts = (int)$pdo->query("SELECT COUNT(*) FROM products")->fetchColumn();
$totalUsers = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'customer'")->fetchColumn();

// Fetch Pending Cash Orders Queue (Counter Verification)
$pendingCashOrders = $pdo->query("SELECT * FROM orders WHERE payment_method = 'cash' AND payment_status = 'pending' AND status NOT IN ('Cancelled') ORDER BY id DESC LIMIT 10")->fetchAll();

// Fetch Recent Orders
$recentOrders = $pdo->query("SELECT * FROM orders ORDER BY id DESC LIMIT 8")->fetchAll();

// Fetch Low Stock Products
$lowStock = $pdo->query("SELECT p.*, c.name_en AS category_name FROM products p JOIN categories c ON p.category_id = c.id WHERE p.stock <= 10 ORDER BY p.stock ASC LIMIT 5")->fetchAll();
?>

<!-- Metric Stat Cards -->
<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-label">Confirmed Paid Revenue</div>
        <div class="stat-val"><?= formatPrice($totalRevenue); ?></div>
        <div style="font-size:0.8rem; color:var(--color-success);">✓ Confirmed paid orders</div>
    </div>
    <div class="stat-card" style="<?= $pendingCashCount > 0 ? 'border-color:#E8C68E; background:#FFFBF3;' : ''; ?>">
        <div class="stat-label">Pending Cash Payments</div>
        <div class="stat-val" style="color:<?= $pendingCashCount > 0 ? '#8A5616' : 'var(--color-deep-text)'; ?>;"><?= number_format($pendingCashCount); ?></div>
        <div style="font-size:0.8rem; color:#8A5616;">
            <a href="orders.php?tab=pending_cash" style="color:inherit; font-weight:600;">
                <?= formatPrice($pendingCashTotal); ?> awaiting counter payment &rarr;
            </a>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Total Orders Placed</div>
        <div class="stat-val"><?= number_format($totalOrders); ?></div>
        <div style="font-size:0.8rem; color:var(--color-secondary-text);">Dine-in, Pickup &amp; Delivery</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Active Desserts / Customers</div>
        <div class="stat-val"><?= number_format($totalProducts); ?> / <?= number_format($totalUsers); ?></div>
        <div style="font-size:0.8rem; color:var(--color-secondary-text);">Catalog &amp; Members</div>
    </div>
</div>

<!-- Quick Actions Navigation Bar -->
<div class="admin-card" style="margin-bottom:26px; background:#FAF7F6;">
    <h3 style="font-size:1.1rem; margin-bottom:14px;">Management Quick Actions</h3>
    <div style="display:flex; flex-wrap:wrap; gap:12px;">
        <a href="orders.php?tab=pending_cash" class="btn btn-primary btn-sm">Pending Cash Orders (<?= $pendingCashCount; ?>)</a>
        <a href="orders.php?tab=paid" class="btn btn-secondary btn-sm">Paid Orders</a>
        <a href="orders.php" class="btn btn-secondary btn-sm">All Orders</a>
        <a href="products.php?action=new" class="btn btn-secondary btn-sm">+ Add New Dessert</a>
        <a href="pairings.php" class="btn btn-secondary btn-sm">Pairings &amp; Discounts</a>
        <a href="banners.php" class="btn btn-secondary btn-sm">Hero Banners</a>
        <a href="settings.php" class="btn btn-secondary btn-sm">Settings</a>
    </div>
</div>

<!-- Counter Cash Payment Management Panel -->
<div class="admin-card" style="margin-bottom:26px; border-left:4px solid #B88235;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px; margin-bottom:16px;">
        <div>
            <h3 style="font-size:1.22rem; margin:0 0 4px 0;">Cash Payment Counter Queue (<?= $pendingCashCount; ?> Pending)</h3>
            <p style="font-size:0.84rem; color:var(--color-secondary-text); margin:0;">
                Search a customer's Order Number when they arrive at the café counter, verify cash received, and click Mark as Paid.
            </p>
        </div>
        <form action="orders.php" method="GET" style="display:flex; gap:8px; align-items:center; margin:0;">
            <input type="text" name="search" class="form-control" placeholder="Search Order #..." style="width:210px; font-size:0.85rem;">
            <button type="submit" class="btn btn-primary btn-sm">Find Order</button>
        </form>
    </div>

    <?php if (empty($pendingCashOrders)): ?>
        <p style="font-size:0.88rem; color:var(--color-secondary-text); margin:0;">
            No pending cash orders awaiting counter payment right now.
            <a href="orders.php?tab=paid" style="margin-left:8px; font-weight:600;">View Paid Orders &rarr;</a>
        </p>
    <?php else: ?>
        <div style="overflow-x:auto;">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>Order #</th>
                        <th>Customer</th>
                        <th>Order Date</th>
                        <th>Fulfillment</th>
                        <th>Payment</th>
                        <th>Total Amount</th>
                        <th>Payment Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pendingCashOrders as $pco): ?>
                        <tr style="background:#FFFBF3;">
                            <td><strong><a href="orders.php?view=<?= $pco['id']; ?>"><?= e($pco['order_number']); ?></a></strong></td>
                            <td><?= e($pco['customer_name']); ?></td>
                            <td style="white-space:nowrap;"><?= date('Y/m/d H:i', strtotime($pco['created_at'])); ?></td>
                            <td><?= e(formatFulfillmentLabel($pco['fulfillment_type'])); ?></td>
                            <td><?= e(formatPaymentMethodLabel($pco['payment_method'])); ?></td>
                            <td style="font-weight:700; color:var(--color-deep-plum);"><?= formatPrice($pco['grand_total']); ?></td>
                            <td><?= renderPaymentStatusBadge($pco['payment_status']); ?></td>
                            <td style="white-space:nowrap;">
                                <a href="orders.php?view=<?= $pco['id']; ?>" class="btn btn-secondary btn-sm" style="padding:4px 10px; font-size:0.75rem;">Details</a>
                                <form action="index.php" method="POST" style="margin:0; display:inline;"
                                      onsubmit="return confirm('Confirm exact cash payment of <?= e(formatPrice($pco['grand_total'])); ?> received for Order <?= e($pco['order_number']); ?>?');">
                                    <input type="hidden" name="action" value="mark_cash_paid">
                                    <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
                                    <input type="hidden" name="order_id" value="<?= $pco['id']; ?>">
                                    <button type="submit" class="btn btn-primary btn-sm" style="padding:4px 10px; font-size:0.75rem; background:#2E7D32; border-color:#2E7D32;">
                                        Mark as Paid
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div style="display:grid; grid-template-columns:2fr 1fr; gap:26px;">
    <!-- Recent Orders Table -->
    <div class="admin-card">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px;">
            <h3 style="font-size:1.25rem;">Recent Orders</h3>
            <a href="orders.php" class="btn btn-secondary btn-sm">View All Orders &rarr;</a>
        </div>

        <div style="overflow-x:auto;">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>Order #</th>
                        <th>Customer</th>
                        <th>Type & Schedule</th>
                        <th>Total</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recentOrders)): ?>
                        <tr><td colspan="6" style="text-align:center; color:var(--color-secondary-text);">No orders found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentOrders as $ro):
                            $fType = $ro['fulfillment_type'];
                            $sched = match($fType) {
                                'delivery' => trim(($ro['delivery_date'] ?? '') . ' ' . ($ro['delivery_time'] ?? '')),
                                'pickup' => trim(($ro['pickup_date'] ?? '') . ' ' . ($ro['pickup_time'] ?? '')),
                                default => 'In-store',
                            };
                        ?>
                            <tr>
                                <td>
                                    <strong><a href="orders.php?view=<?= $ro['id']; ?>" style="color:var(--color-deep-plum);"><?= e($ro['order_number']); ?></a></strong>
                                    <div style="font-size:0.75rem; color:var(--color-secondary-text);"><?= date('M d, H:i', strtotime($ro['created_at'])); ?></div>
                                </td>
                                <td>
                                    <div><?= e($ro['customer_name']); ?></div>
                                    <div style="font-size:0.75rem; color:var(--color-secondary-text);"><?= e($ro['customer_phone']); ?></div>
                                </td>
                                <td>
                                    <span class="badge <?= $fType === 'delivery' ? 'badge-limited' : 'badge-available'; ?>">
                                        <?= e(formatFulfillmentLabel($fType)); ?>
                                    </span>
                                    <div style="font-size:0.75rem; color:var(--color-secondary-text); margin-top:2px;"><?= e($sched); ?></div>
                                </td>
                                <td>
                                    <div style="font-weight:700; color:var(--color-deep-plum);"><?= formatPrice($ro['grand_total']); ?></div>
                                    <div style="font-size:0.74rem; color:var(--color-secondary-text); margin:2px 0;">
                                        <?= e(formatPaymentMethodLabel($ro['payment_method'], $ro['payment_provider'] ?? null)); ?>
                                    </div>
                                    <?= renderPaymentStatusBadge($ro['payment_status'] ?? 'pending'); ?>
                                </td>
                                <td>
                                    <form action="index.php" method="POST" style="margin:0;">
                                        <input type="hidden" name="action" value="quick_status_update">
                                        <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
                                        <input type="hidden" name="order_id" value="<?= $ro['id']; ?>">
                                        <select name="status" class="form-control" style="font-size:0.8rem; padding:4px 8px; width:auto;" onchange="this.form.submit();">
                                            <?php
                                            $allStatuses = ['Order Received', 'Preparing', 'Ready for Pickup', 'Out for Delivery', 'Completed', 'Delivered', 'Cancelled'];
                                            foreach ($allStatuses as $st): ?>
                                                <option value="<?= $st; ?>" <?= $ro['status'] === $st ? 'selected' : ''; ?>><?= $st; ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </form>
                                </td>
                                <td>
                                    <a href="orders.php?view=<?= $ro['id']; ?>" class="btn btn-secondary btn-sm" style="padding:4px 10px; font-size:0.75rem;">Details</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Right: Low Stock & Store Info -->
    <div>
        <div class="admin-card">
            <h3 style="font-size:1.15rem; margin-bottom:14px; color:var(--color-danger);">Inventory Alerts</h3>
            <?php if (empty($lowStock)): ?>
                <p style="font-size:0.88rem; color:var(--color-secondary-text);">All desserts have adequate inventory.</p>
            <?php else: ?>
                <div style="display:flex; flex-direction:column; gap:12px;">
                    <?php foreach ($lowStock as $ls): ?>
                        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid var(--color-border-light); padding-bottom:8px; font-size:0.88rem;">
                            <div>
                                <strong><?= e($ls['name_en']); ?></strong>
                                <div style="font-size:0.75rem; color:var(--color-secondary-text);"><?= e($ls['category_name']); ?></div>
                            </div>
                            <div style="text-align:right;">
                                <span class="badge <?= $ls['stock'] <= 0 ? 'badge-sold-out' : 'badge-limited'; ?>">
                                    <?= $ls['stock']; ?> left
                                </span>
                                <div style="margin-top:4px;">
                                    <a href="products.php?action=edit&id=<?= $ls['id']; ?>" style="font-size:0.75rem;">Edit Stock &rarr;</a>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="admin-card" style="background:#FAF8F7;">
            <h3 style="font-size:1.15rem; margin-bottom:12px;">Store Information</h3>
            <p style="font-size:0.85rem; color:var(--color-secondary-text); line-height:1.7;">
                <strong>Ginza Flagship Boutique</strong><br>
                Currency: <strong>Japanese Yen (¥ / JPY)</strong><br>
                Service Fee: <strong><?= formatPrice(getShopSetting($pdo, 'service_fee', '150')); ?></strong><br>
                Store Hours: <strong><?= e(getShopSetting($pdo, 'business_hours_display', '10:00 AM - 8:00 PM')); ?></strong>
            </p>
            <div style="margin-top:14px;">
                <a href="settings.php" class="btn btn-secondary btn-sm btn-block">Edit Shop Settings &rarr;</a>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
