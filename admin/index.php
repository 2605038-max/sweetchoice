<?php
/**
 * Sweet Choice - Admin Dashboard Overview
 */

require_once __DIR__ . '/lang.php';
$adminTitle = adminT('Dashboard Overview', 'ダッシュボード概要');
require_once __DIR__ . '/header.php';

ensureOrderPaymentColumns($pdo);

// Quick POST actions (strictly authorized staff + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!isAdmin()) {
        http_response_code(403);
        exit(adminT('Forbidden: Authorized staff only.', 'アクセス権限がありません（管理者専用）。'));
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
                $statusDisp = adminOrderStatusLabel($newStatus);
                setFlash('success', adminT(
                    "Order #{$orderId} status updated to: {$statusDisp}",
                    "注文 #{$orderId} のステータスを「{$statusDisp}」に更新しました。"
                ));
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
                        $amtFormatted = formatPrice((int)$ordRow['grand_total']);
                        setFlash('success', adminT(
                            "Cash payment confirmed for Order {$ordRow['order_number']} ({$amtFormatted}). Status updated to PAID.",
                            "注文 {$ordRow['order_number']}（{$amtFormatted}）の現金お支払いを確認しました。ステータスをお支払い済みに更新しました。"
                        ));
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
$lowStock = $pdo->query("SELECT p.*, c.name_en AS category_name, c.name_ja AS category_name_ja FROM products p JOIN categories c ON p.category_id = c.id WHERE p.stock <= 10 ORDER BY p.stock ASC LIMIT 5")->fetchAll();
?>

<!-- Metric Stat Cards -->
<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-label"><?= e(adminT('Confirmed Paid Revenue', '確定売上（お支払い済み）')); ?></div>
        <div class="stat-val"><?= formatPrice($totalRevenue); ?></div>
        <div style="font-size:0.8rem; color:var(--color-success);">&#10003; <?= e(adminT('Confirmed paid orders', '支払い確認済みの注文合計')); ?></div>
    </div>
    <div class="stat-card" style="<?= $pendingCashCount > 0 ? 'border-color:#E8C68E; background:#FFFBF3;' : ''; ?>">
        <div class="stat-label"><?= e(adminT('Pending Cash Payments', '現金お支払い待ち')); ?></div>
        <div class="stat-val" style="color:<?= $pendingCashCount > 0 ? '#8A5616' : 'var(--color-deep-text)'; ?>;"><?= number_format($pendingCashCount); ?></div>
        <div style="font-size:0.8rem; color:#8A5616;">
            <a href="orders.php?tab=pending_cash" style="color:inherit; font-weight:600;">
                <?= formatPrice($pendingCashTotal); ?> <?= e(adminT('awaiting counter payment', '店頭レジ支払い待ち')); ?> &rarr;
            </a>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-label"><?= e(adminT('Total Orders Placed', '総注文数')); ?></div>
        <div class="stat-val"><?= number_format($totalOrders); ?></div>
        <div style="font-size:0.8rem; color:var(--color-secondary-text);"><?= e(adminT('Dine-in, Pickup & Delivery', '店内飲食・店舗受取・配達')); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label"><?= e(adminT('Active Desserts / Customers', '登録商品数 / 会員数')); ?></div>
        <div class="stat-val"><?= number_format($totalProducts); ?> / <?= number_format($totalUsers); ?></div>
        <div style="font-size:0.8rem; color:var(--color-secondary-text);"><?= e(adminT('Catalog & Members', '商品カタログ・登録顧客')); ?></div>
    </div>
</div>

<!-- Quick Actions Navigation Bar -->
<div class="admin-card" style="margin-bottom:26px; background:#FAF7F6;">
    <h3 style="font-size:1.1rem; margin-bottom:14px;"><?= e(adminT('Management Quick Actions', '管理クイックアクション')); ?></h3>
    <div style="display:flex; flex-wrap:wrap; gap:12px;">
        <a href="orders.php?tab=pending_cash" class="btn btn-primary btn-sm"><?= e(adminT('Pending Cash Orders', '現金お支払い待ち')); ?> (<?= $pendingCashCount; ?>)</a>
        <a href="orders.php?tab=paid" class="btn btn-secondary btn-sm"><?= e(adminT('Paid Orders', 'お支払い済み注文')); ?></a>
        <a href="orders.php" class="btn btn-secondary btn-sm"><?= e(adminT('All Orders', 'すべての注文')); ?></a>
        <a href="products.php?action=new" class="btn btn-secondary btn-sm"><?= e(adminT('+ Add New Dessert', '+ 新商品を追加')); ?></a>
        <a href="pairings.php" class="btn btn-secondary btn-sm"><?= e(adminT('Pairings & Discounts', 'ペアリング・割引')); ?></a>
        <a href="banners.php" class="btn btn-secondary btn-sm"><?= e(adminT('Hero Banners', 'ヒーローバナー')); ?></a>
        <a href="settings.php" class="btn btn-secondary btn-sm"><?= e(adminT('Settings', '店舗設定')); ?></a>
    </div>
</div>

<!-- Counter Cash Payment Management Panel -->
<div class="admin-card" style="margin-bottom:26px; border-left:4px solid #B88235;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px; margin-bottom:16px;">
        <div>
            <h3 style="font-size:1.22rem; margin:0 0 4px 0;">
                <?= e(adminT("Cash Payment Counter Queue ({$pendingCashCount} Pending)", "店頭レジ 現金お支払い待ち一覧（{$pendingCashCount}件）")); ?>
            </h3>
            <p style="font-size:0.84rem; color:var(--color-secondary-text); margin:0;">
                <?= e(adminT(
                    "Search a customer's Order Number when they arrive at the café counter, verify cash received, and click Mark as Paid.",
                    'お客様がレジにお越しの際、注文番号で検索して現金の受領を確認し、「支払い済みにする」を押してください。'
                )); ?>
            </p>
        </div>
        <form action="orders.php" method="GET" style="display:flex; gap:8px; align-items:center; margin:0;">
            <input type="text" name="search" class="form-control" placeholder="<?= e(adminT('Search Order #...', '注文番号で検索...')); ?>" style="width:210px; font-size:0.85rem;">
            <button type="submit" class="btn btn-primary btn-sm"><?= e(adminT('Find Order', '注文を検索')); ?></button>
        </form>
    </div>

    <?php if (empty($pendingCashOrders)): ?>
        <p style="font-size:0.88rem; color:var(--color-secondary-text); margin:0;">
            <?= e(adminT('No pending cash orders awaiting counter payment right now.', '現在、店頭レジでのお支払い待ちの現金注文はありません。')); ?>
            <a href="orders.php?tab=paid" style="margin-left:8px; font-weight:600;"><?= e(adminT('View Paid Orders', 'お支払い済み注文を見る')); ?> &rarr;</a>
        </p>
    <?php else: ?>
        <div style="overflow-x:auto;">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th><?= e(adminT('Order #', '注文番号')); ?></th>
                        <th><?= e(adminT('Customer', 'お客様')); ?></th>
                        <th><?= e(adminT('Order Date', '注文日時')); ?></th>
                        <th><?= e(adminT('Fulfillment', '受け取り方法')); ?></th>
                        <th><?= e(adminT('Payment', 'お支払い方法')); ?></th>
                        <th><?= e(adminT('Total Amount', '合計金額')); ?></th>
                        <th><?= e(adminT('Payment Status', 'お支払い状況')); ?></th>
                        <th><?= e(adminT('Action', '操作')); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pendingCashOrders as $pco):
                        $confirmMsg = adminT(
                            'Confirm exact cash payment of ' . formatPrice($pco['grand_total']) . ' received for Order ' . $pco['order_number'] . '?',
                            '注文 ' . $pco['order_number'] . ' の現金 ' . formatPrice($pco['grand_total']) . ' を受領済みとして確定しますか？'
                        );
                    ?>
                        <tr style="background:#FFFBF3;">
                            <td><strong><a href="orders.php?view=<?= $pco['id']; ?>"><?= e($pco['order_number']); ?></a></strong></td>
                            <td><?= e($pco['customer_name']); ?></td>
                            <td style="white-space:nowrap;"><?= date('Y/m/d H:i', strtotime($pco['created_at'])); ?></td>
                            <td><?= e(adminFulfillmentLabel($pco['fulfillment_type'])); ?></td>
                            <td><?= e(adminPaymentMethodLabel($pco['payment_method'])); ?></td>
                            <td style="font-weight:700; color:var(--color-deep-plum);"><?= formatPrice($pco['grand_total']); ?></td>
                            <td><?= renderAdminPaymentStatusBadge($pco['payment_status']); ?></td>
                            <td style="white-space:nowrap;">
                                <a href="orders.php?view=<?= $pco['id']; ?>" class="btn btn-secondary btn-sm" style="padding:4px 10px; font-size:0.75rem;"><?= e(adminT('Details', '詳細')); ?></a>
                                <form action="index.php" method="POST" style="margin:0; display:inline;"
                                      onsubmit="return confirm('<?= e($confirmMsg); ?>');">
                                    <input type="hidden" name="action" value="mark_cash_paid">
                                    <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
                                    <input type="hidden" name="order_id" value="<?= $pco['id']; ?>">
                                    <button type="submit" class="btn btn-primary btn-sm" style="padding:4px 10px; font-size:0.75rem; background:#2E7D32; border-color:#2E7D32;">
                                        <?= e(adminT('Mark as Paid', '支払い済みにする')); ?>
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
            <h3 style="font-size:1.25rem;"><?= e(adminT('Recent Orders', '最近の注文')); ?></h3>
            <a href="orders.php" class="btn btn-secondary btn-sm"><?= e(adminT('View All Orders', 'すべての注文を見る')); ?> &rarr;</a>
        </div>

        <div style="overflow-x:auto;">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th><?= e(adminT('Order #', '注文番号')); ?></th>
                        <th><?= e(adminT('Customer', 'お客様')); ?></th>
                        <th><?= e(adminT('Type & Schedule', '種別・日時')); ?></th>
                        <th><?= e(adminT('Total', '金額')); ?></th>
                        <th><?= e(adminT('Status', 'ステータス')); ?></th>
                        <th><?= e(adminT('Action', '操作')); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recentOrders)): ?>
                        <tr><td colspan="6" style="text-align:center; color:var(--color-secondary-text);"><?= e(adminT('No orders found.', '注文はまだありません。')); ?></td></tr>
                    <?php else: ?>
                        <?php foreach ($recentOrders as $ro):
                            $fType = $ro['fulfillment_type'];
                            $sched = match($fType) {
                                'delivery' => trim(($ro['delivery_date'] ?? '') . ' ' . ($ro['delivery_time'] ?? '')),
                                'pickup' => trim(($ro['pickup_date'] ?? '') . ' ' . ($ro['pickup_time'] ?? '')),
                                default => adminT('In-store', '店内'),
                            };
                        ?>
                            <tr>
                                <td>
                                    <strong><a href="orders.php?view=<?= $ro['id']; ?>" style="color:var(--color-deep-plum);"><?= e($ro['order_number']); ?></a></strong>
                                    <div style="font-size:0.75rem; color:var(--color-secondary-text);"><?= date(isAdminJapanese() ? 'Y/m/d H:i' : 'M d, H:i', strtotime($ro['created_at'])); ?></div>
                                </td>
                                <td>
                                    <div><?= e($ro['customer_name']); ?></div>
                                    <div style="font-size:0.75rem; color:var(--color-secondary-text);"><?= e($ro['customer_phone']); ?></div>
                                </td>
                                <td>
                                    <span class="badge <?= $fType === 'delivery' ? 'badge-limited' : 'badge-available'; ?>">
                                        <?= e(adminFulfillmentLabel($fType)); ?>
                                    </span>
                                    <div style="font-size:0.75rem; color:var(--color-secondary-text); margin-top:2px;"><?= e($sched); ?></div>
                                </td>
                                <td>
                                    <div style="font-weight:700; color:var(--color-deep-plum);"><?= formatPrice($ro['grand_total']); ?></div>
                                    <div style="font-size:0.74rem; color:var(--color-secondary-text); margin:2px 0;">
                                        <?= e(adminPaymentMethodLabel($ro['payment_method'], $ro['payment_provider'] ?? null)); ?>
                                    </div>
                                    <?= renderAdminPaymentStatusBadge($ro['payment_status'] ?? 'pending'); ?>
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
                                                <option value="<?= e($st); ?>" <?= $ro['status'] === $st ? 'selected' : ''; ?>><?= e(adminOrderStatusLabel($st)); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </form>
                                </td>
                                <td>
                                    <a href="orders.php?view=<?= $ro['id']; ?>" class="btn btn-secondary btn-sm" style="padding:4px 10px; font-size:0.75rem;"><?= e(adminT('Details', '詳細')); ?></a>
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
            <h3 style="font-size:1.15rem; margin-bottom:14px; color:var(--color-danger);"><?= e(adminT('Inventory Alerts', '在庫アラート')); ?></h3>
            <?php if (empty($lowStock)): ?>
                <p style="font-size:0.88rem; color:var(--color-secondary-text);"><?= e(adminT('All desserts have adequate inventory.', 'すべての商品の在庫は十分にあります。')); ?></p>
            <?php else: ?>
                <div style="display:flex; flex-direction:column; gap:12px;">
                    <?php foreach ($lowStock as $ls): ?>
                        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid var(--color-border-light); padding-bottom:8px; font-size:0.88rem;">
                            <div>
                                <strong><?= e(adminLocalizedName($ls, 'name_en', 'name_ja')); ?></strong>
                                <div style="font-size:0.75rem; color:var(--color-secondary-text);"><?= e(adminLocalizedName($ls, 'category_name', 'category_name_ja')); ?></div>
                            </div>
                            <div style="text-align:right;">
                                <span class="badge <?= $ls['stock'] <= 0 ? 'badge-sold-out' : 'badge-limited'; ?>">
                                    <?= e(adminT($ls['stock'] . ' left', '残り ' . $ls['stock'] . '個')); ?>
                                </span>
                                <div style="margin-top:4px;">
                                    <a href="products.php?action=edit&id=<?= $ls['id']; ?>" style="font-size:0.75rem;"><?= e(adminT('Edit Stock', '在庫を編集')); ?> &rarr;</a>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="admin-card" style="background:#FAF8F7;">
            <h3 style="font-size:1.15rem; margin-bottom:12px;"><?= e(adminT('Store Information', '店舗情報')); ?></h3>
            <p style="font-size:0.85rem; color:var(--color-secondary-text); line-height:1.7;">
                <strong><?= e(adminT('Ginza Flagship Boutique', '銀座フラッグシップブティック')); ?></strong><br>
                <?= e(adminT('Currency:', '通貨:')); ?> <strong><?= e(adminT('Japanese Yen (¥ / JPY)', '日本円（¥ / JPY）')); ?></strong><br>
                <?= e(adminT('Service Fee:', 'サービス料:')); ?> <strong><?= formatPrice(getShopSetting($pdo, 'service_fee', '150')); ?></strong><br>
                <?= e(adminT('Store Hours:', '営業時間:')); ?> <strong><?= e(getShopSetting($pdo, 'business_hours_display', '10:00 AM - 8:00 PM')); ?></strong>
            </p>
            <div style="margin-top:14px;">
                <a href="settings.php" class="btn btn-secondary btn-sm btn-block"><?= e(adminT('Edit Shop Settings', '店舗設定を編集')); ?> &rarr;</a>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
