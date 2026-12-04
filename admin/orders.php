<?php
/**
 * Sweet Choice - Admin Orders & Cash Payment Management
 * Track customer orders, search by Order Number, filter by Payment Status / Order Status,
 * confirm Dine-in Cash Payments at the counter ("Mark as Paid"), and inspect receipts.
 */

require_once __DIR__ . '/lang.php';
$adminTitle = adminT('Manage Orders & Cash Payments', '注文・現金支払い管理');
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
        exit(adminT('Forbidden: Authorized staff only.', 'アクセス権限がありません（管理者専用）。'));
    }

    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('danger', adminT('Security token expired. Please refresh and try again.', 'セキュリティトークンの有効期限が切れました。ページを再読み込みして再度お試しください。'));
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
            $statusDisp = adminOrderStatusLabel($newStatus);
            setFlash('success', adminT(
                "Order #{$orderId} status changed to '{$statusDisp}'.",
                "注文 #{$orderId} のステータスを「{$statusDisp}」に変更しました。"
            ));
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
                setFlash('danger', adminT('Order not found.', '注文が見つかりません。'));
            } elseif (strtolower((string)$target['payment_method']) !== 'cash') {
                setFlash('warning', adminT(
                    "Order {$target['order_number']} is not a Cash payment order.",
                    "注文 {$target['order_number']} は現金払いの注文ではありません。"
                ));
            } elseif (strtolower((string)$target['payment_status']) === 'paid') {
                setFlash('info', adminT(
                    "Order {$target['order_number']} is already marked as Paid.",
                    "注文 {$target['order_number']} はすでにお支払い済みです。"
                ));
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
                    $amtFormatted = formatPrice((int)$target['grand_total']);
                    setFlash(
                        'success',
                        adminT(
                            "Cash payment confirmed for Order {$target['order_number']} ({$amtFormatted}). Payment status updated to PAID and customer receipt updated automatically.",
                            "注文 {$target['order_number']}（{$amtFormatted}）の現金お支払いを確認しました。お支払い状況が「お支払い済み」となり、お客様の領収書も自動更新されました。"
                        )
                    );
                } else {
                    setFlash('info', adminT(
                        "Order {$target['order_number']} could not be updated (it may already be paid).",
                        "注文 {$target['order_number']} を更新できませんでした（すでにお支払い済みの可能性があります）。"
                    ));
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
    $detailConfirmMsg = adminT(
        'Confirm exact cash payment of ' . formatPrice($selectedOrder['grand_total']) . ' received for Order ' . $selectedOrder['order_number'] . '? This will immediately mark the order as PAID.',
        '注文 ' . $selectedOrder['order_number'] . ' の現金 ' . formatPrice($selectedOrder['grand_total']) . ' を受領済みとして確定しますか？ただちに「お支払い済み」に更新されます。'
    );
?>
    <!-- Detailed Order & Cash Payment Verification View -->
    <div class="admin-card" style="max-width:940px; margin:0 auto 30px auto;">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:20px; padding-bottom:14px; border-bottom:1px solid var(--color-border);">
            <div>
                <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                    <h2 style="font-size:1.45rem; margin:0;"><?= e(adminT('Order #', '注文番号 #')); ?><?= e($selectedOrder['order_number']); ?></h2>
                    <?= renderAdminPaymentStatusBadge($selectedOrder['payment_status']); ?>
                    <?= renderAdminOrderStatusBadge($selectedOrder['status']); ?>
                </div>
                <div style="font-size:0.85rem; color:var(--color-secondary-text); margin-top:4px;">
                    <?= e(adminT('Placed on', '注文日時:')); ?> <?= date('Y/m/d H:i', strtotime($selectedOrder['created_at'])); ?>
                </div>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <a href="../public/order-confirmation.php?order=<?= urlencode($selectedOrder['order_number']); ?>" target="_blank" class="btn btn-secondary btn-sm">
                    <?= e($selIsPaid ? adminT('Official Receipt', '公式領収書') : adminT('Order Confirmation', '注文確認書')); ?>
                </a>
                <a href="../public/receipt-pdf.php?order=<?= urlencode($selectedOrder['order_number']); ?>" class="btn btn-secondary btn-sm">
                    <?= e($selIsPaid ? adminT('Download Receipt PDF', '領収書PDFをダウンロード') : adminT('Download Confirmation PDF', '注文確認書PDFをダウンロード')); ?>
                </a>
                <a href="<?= e(buildOrdersReturnUrl(0, $viewTab, $filterStatus, $filterPaymentStatus, $searchOrder)); ?>" class="btn btn-secondary btn-sm">&larr; <?= e(adminT('Back to Orders List', '注文一覧に戻る')); ?></a>
            </div>
        </div>

        <!-- Staff Cash Payment Verification Box -->
        <?php if ($selIsCash && !$selIsPaid): ?>
            <div style="background:#FFF9EE; border:1px solid #E8C68E; border-left:4px solid #B88235; border-radius:var(--radius-sm); padding:18px 22px; margin-bottom:20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px;">
                <div>
                    <div style="font-size:0.88rem; font-weight:800; color:#8A5616; letter-spacing:0.05em; margin-bottom:4px;">
                        <?= e(adminT('COUNTER CASH PAYMENT VERIFICATION — PAYMENT PENDING', '店頭レジ 現金支払い確認 — お支払い待ち')); ?>
                    </div>
                    <p style="margin:0; font-size:0.92rem; color:var(--color-text-primary);">
                        <?php if (isAdminJapanese()): ?>
                            注文内容をご確認のうえ、店頭レジにて現金 <strong><?= formatPrice($selectedOrder['grand_total']); ?></strong> を受領してから確定してください。
                        <?php else: ?>
                            Verify the ordered items and collect exact cash amount <strong><?= formatPrice($selectedOrder['grand_total']); ?></strong> at the counter before confirming.
                        <?php endif; ?>
                    </p>
                </div>
                <form action="<?= e(buildOrdersReturnUrl($selectedOrder['id'], $viewTab, $filterStatus, $filterPaymentStatus, $searchOrder)); ?>" method="POST" style="margin:0;"
                      onsubmit="return confirm('<?= e($detailConfirmMsg); ?>');">
                    <input type="hidden" name="action" value="mark_cash_paid">
                    <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
                    <input type="hidden" name="order_id" value="<?= $selectedOrder['id']; ?>">
                    <input type="hidden" name="return_to_view" value="<?= $selectedOrder['id']; ?>">
                    <button type="submit" class="btn btn-primary" style="background:#2E7D32; border-color:#2E7D32; font-weight:700;">
                        <?= e(adminT('Mark as Paid', '支払い済みにする')); ?>
                    </button>
                </form>
            </div>
        <?php elseif ($selIsPaid): ?>
            <div style="background:#F1FAF0; border:1px solid #B8E4AE; border-left:4px solid #2E7D32; border-radius:var(--radius-sm); padding:14px 20px; margin-bottom:20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                <div>
                    <div style="font-size:0.86rem; font-weight:800; color:#265B1D; letter-spacing:0.05em;">
                        <?= e(adminT('PAYMENT COMPLETED — PAID', 'お支払い完了 — 支払い済み')); ?>
                    </div>
                    <div style="font-size:0.86rem; color:#2B5E23; margin-top:3px;">
                        <?= e(adminT('Confirmed at:', '確認日時:')); ?> <strong><?= e($selPaidAt ?: date('Y/m/d H:i', strtotime($selectedOrder['created_at']))); ?></strong>
                        <?php if ($selConfirmedBy !== ''): ?>
                            &bull; <?= e(adminT('Confirmed by staff:', '確認スタッフ:')); ?> <strong><?= e($selConfirmedBy); ?></strong>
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
                <strong><?= e(adminT('Order Status:', '注文ステータス:')); ?></strong>
                <?= renderAdminOrderStatusBadge($selectedOrder['status']); ?>
            </div>
            <form action="<?= e(buildOrdersReturnUrl($selectedOrder['id'], $viewTab, $filterStatus, $filterPaymentStatus, $searchOrder)); ?>" method="POST" style="display:flex; align-items:center; gap:10px; margin:0;">
                <input type="hidden" name="action" value="update_order_status">
                <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
                <input type="hidden" name="order_id" value="<?= $selectedOrder['id']; ?>">
                <select name="status" class="form-control" style="width:auto;">
                    <?php
                    $allStatuses = ['Order Received', 'Preparing', 'Ready for Pickup', 'Out for Delivery', 'Completed', 'Delivered', 'Cancelled'];
                    foreach ($allStatuses as $st): ?>
                        <option value="<?= e($st); ?>" <?= $selectedOrder['status'] === $st ? 'selected' : ''; ?>><?= e(adminOrderStatusLabel($st)); ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-primary btn-sm"><?= e(adminT('Update Status', 'ステータスを更新')); ?></button>
            </form>
        </div>

        <!-- Customer & Fulfillment Breakdown -->
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:24px; margin-bottom:24px; font-size:0.95rem;">
            <div style="background:#FFFDFD; border:1px solid var(--color-border); padding:16px; border-radius:var(--radius-sm);">
                <h4 style="color:var(--color-deep-plum); margin-bottom:10px;"><?= e(adminT('Customer & Payment Details', 'お客様・お支払い情報')); ?></h4>
                <p><strong><?= e(adminT('Name:', '氏名:')); ?></strong> <?= e($selectedOrder['customer_name']); ?></p>
                <p><strong><?= e(adminT('Email:', 'メール:')); ?></strong> <?= e($selectedOrder['customer_email']); ?></p>
                <p><strong><?= e(adminT('Phone:', '電話番号:')); ?></strong> <?= e($selectedOrder['customer_phone']); ?></p>
                <p><strong><?= e(adminT('Payment Method:', 'お支払い方法:')); ?></strong> <?= e(adminPaymentMethodLabel($selectedOrder['payment_method'], $selectedOrder['payment_provider'] ?? null)); ?></p>
                <p><strong><?= e(adminT('Payment Status:', 'お支払い状況:')); ?></strong> <?= renderAdminPaymentStatusBadge($selectedOrder['payment_status']); ?></p>
                <?php if ($selIsPaid && $selPaidAt): ?>
                    <p><strong><?= e(adminT('Paid At:', '支払い確認日時:')); ?></strong> <?= e($selPaidAt); ?></p>
                <?php endif; ?>
                <?php if ($selConfirmedBy !== ''): ?>
                    <p><strong><?= e(adminT('Confirmed By:', '確認スタッフ:')); ?></strong> <?= e($selConfirmedBy); ?></p>
                <?php endif; ?>
            </div>

            <div style="background:#FFFDFD; border:1px solid var(--color-border); padding:16px; border-radius:var(--radius-sm);">
                <h4 style="color:var(--color-deep-plum); margin-bottom:10px;">
                    <?= e($isDelivery
                        ? adminT('Delivery Details', '配達詳細')
                        : ($isDineIn ? adminT('Dine-in (店内) Details', '店内飲食詳細') : adminT('Store Pickup Details', '店舗受取詳細'))); ?>
                </h4>
                <p><strong><?= e(adminT('Fulfillment Method:', '受け取り方法:')); ?></strong> <?= e(adminFulfillmentLabel($fType)); ?></p>
                <?php if ($isDineIn): ?>
                    <p><strong><?= e(adminT('Location:', '場所:')); ?></strong> <?= e(adminT('Ginza Boutique Café (In-store dining)', '銀座ブティックカフェ（店内ご飲食）')); ?></p>
                <?php else: ?>
                    <p>
                        <strong><?= e(adminT('Scheduled Date & Time:', '予定日時:')); ?></strong><br>
                        <?= e($isDelivery ? $selectedOrder['delivery_date'] . ' @ ' . $selectedOrder['delivery_time'] : $selectedOrder['pickup_date'] . ' @ ' . $selectedOrder['pickup_time']); ?>
                    </p>
                <?php endif; ?>
                <?php if ($isDelivery): ?>
                    <p><strong><?= e(adminT('Address:', 'お届け先住所:')); ?></strong> <?= e($selectedOrder['address']); ?> <?= e($selectedOrder['apartment']); ?> (〒<?= e($selectedOrder['postal_code']); ?>)</p>
                    <p><strong><?= e(adminT('Distance Tier:', '配達距離区分:')); ?></strong> <?= $selectedOrder['distance_km']; ?> km</p>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!empty($selectedOrder['notes'])): ?>
            <div style="background:#FFF9F6; border-left:3px solid var(--color-warning); padding:12px; border-radius:var(--radius-sm); margin-bottom:24px; font-size:0.9rem;">
                <strong><?= e(adminT('Special Notes:', 'ご要望・備考:')); ?></strong> <?= e($selectedOrder['notes']); ?>
            </div>
        <?php endif; ?>

        <!-- Items Table -->
        <table class="admin-table" style="margin-bottom:20px;">
            <thead>
                <tr>
                    <th><?= e(adminT('Item', '商品名')); ?></th>
                    <th style="text-align:center;"><?= e(adminT('Qty', '数量')); ?></th>
                    <th style="text-align:right;"><?= e(adminT('Unit Price (JPY)', '単価（税込）')); ?></th>
                    <th style="text-align:right;"><?= e(adminT('Line Total', '小計')); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($selectedItems as $item): ?>
                    <tr>
                        <td>
                            <strong><?= e($item['product_name']); ?></strong>
                            <?php if (!empty($item['discount_amount']) && (int)$item['discount_amount'] > 0): ?>
                                <span class="badge" style="background:#FFE6EB; color:#C44569; font-size:0.75rem; padding:2px 6px; margin-left:4px;">
                                    <?= e(adminT('Pairing Discount', 'ペアリング割引')); ?> (-<?= formatPrice($item['discount_amount']); ?>)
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
                <span><?= e(adminT('Product Subtotal:', '商品小計:')); ?></span>
                <span><?= formatPrice($selEligibleSub); ?></span>
            </div>
            <?php if ($selPairingDisc > 0): ?>
                <div class="summary-row" style="color:#2E7D32; font-weight:600;">
                    <span><?= e(adminT('Pairing Bundle Discount:', 'ペアリングセット割引:')); ?></span>
                    <span>-<?= formatPrice($selPairingDisc); ?></span>
                </div>
            <?php endif; ?>
            <?php if ($selGameDisc > 0): ?>
                <div class="summary-row" style="color:#2E7D32; font-weight:600;">
                    <span><?= e(adminT('Mini-Game Discount:', 'ミニゲーム割引:')); ?></span>
                    <span>-<?= formatPrice($selGameDisc); ?></span>
                </div>
            <?php endif; ?>
            <?php if ((int)$selectedOrder['customization_total'] > 0): ?>
                <div class="summary-row">
                    <span><?= e(adminT('Customization Total:', 'カスタマイズ合計:')); ?></span>
                    <span><?= formatPrice($selectedOrder['customization_total']); ?></span>
                </div>
            <?php endif; ?>
            <?php if ((int)$selectedOrder['service_fee'] > 0): ?>
                <div class="summary-row">
                    <span><?= e(adminT('Service Fee:', 'サービス料:')); ?></span>
                    <span><?= formatPrice($selectedOrder['service_fee']); ?></span>
                </div>
            <?php endif; ?>
            <?php if ((int)$selectedOrder['delivery_fee'] > 0): ?>
                <div class="summary-row">
                    <span><?= e(adminT('Delivery Fee:', '配送料:')); ?></span>
                    <span><?= formatPrice($selectedOrder['delivery_fee']); ?></span>
                </div>
            <?php endif; ?>
            <div class="summary-row grand-total-row">
                <span><?= e(adminT('Total Amount:', 'お支払い合計:')); ?></span>
                <span><?= formatPrice($selectedOrder['grand_total']); ?></span>
            </div>
        </div>
    </div>
<?php endif; ?>

<!-- Cash Payment & Order Management Overview -->
<div class="admin-card">
    <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:18px; flex-wrap:wrap; gap:14px;">
        <div>
            <h2 style="font-size:1.45rem; margin:0 0 4px 0;">
                <?= e(adminT('Order & Cash Payment Management', '注文・現金支払い管理')); ?> (<?= count($orders); ?>)
            </h2>
            <p style="font-size:0.86rem; color:var(--color-secondary-text); margin:0;">
                <?= e(adminT(
                    'Search by Order Number, filter by Payment Status, and confirm Dine-in Cash Payments at the counter.',
                    '注文番号での検索、お支払い状況での絞り込み、店頭レジでの現金支払い確定を行えます。'
                )); ?>
            </p>
        </div>

        <!-- Primary Cash Payment View Tabs -->
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <a href="orders.php?tab=all" class="btn btn-sm <?= $viewTab === 'all' && $filterPaymentStatus === 'all' ? 'btn-primary' : 'btn-cream'; ?>">
                <?= e(adminT('All Orders', 'すべての注文')); ?> (<?= $allOrdersCount; ?>)
            </a>
            <a href="orders.php?tab=pending_cash" class="btn btn-sm <?= $viewTab === 'pending_cash' ? 'btn-primary' : 'btn-cream'; ?>"
               style="<?= $viewTab !== 'pending_cash' && $pendingCashCount > 0 ? 'border-color:#D9A75E; color:#8A5616; background:#FFF8EB;' : ''; ?>">
                <?= e(adminT('Pending Cash Orders', '現金お支払い待ち')); ?> (<?= $pendingCashCount; ?>)
                <?php if ($pendingCashAmount > 0): ?>
                    &middot; <?= formatPrice($pendingCashAmount); ?>
                <?php endif; ?>
            </a>
            <a href="orders.php?tab=paid" class="btn btn-sm <?= $viewTab === 'paid' ? 'btn-primary' : 'btn-cream'; ?>">
                <?= e(adminT('Paid Orders', 'お支払い済み注文')); ?> (<?= $paidOrdersCount; ?>)
            </a>
        </div>
    </div>

    <!-- Search by Order Number + Payment Status & Order Status Filters -->
    <form method="GET" action="orders.php" style="display:flex; flex-wrap:wrap; gap:10px; align-items:center; background:#FAF6F0; border:1px solid var(--color-border); border-radius:var(--radius-sm); padding:14px 16px; margin-bottom:20px;">
        <div style="flex:1 1 240px;">
            <input type="text"
                   name="search"
                   value="<?= e($searchOrder); ?>"
                   placeholder="<?= e(adminT('Search by Order Number (e.g. SWC-20261201-...) or Customer Name', '注文番号（例: SWC-20261201-...）またはお客様名で検索')); ?>"
                   class="form-control"
                   style="font-size:0.88rem;">
        </div>

        <select name="payment_status" class="form-control" style="width:auto; font-size:0.86rem;">
            <option value="all" <?= $filterPaymentStatus === 'all' ? 'selected' : ''; ?>><?= e(adminT('All Payment Statuses', 'すべてのお支払い状況')); ?></option>
            <option value="pending" <?= $filterPaymentStatus === 'pending' ? 'selected' : ''; ?>><?= e(adminT('Payment Pending', 'お支払い待ち')); ?></option>
            <option value="paid" <?= $filterPaymentStatus === 'paid' ? 'selected' : ''; ?>><?= e(adminT('Paid', 'お支払い済み')); ?></option>
        </select>

        <select name="status" class="form-control" style="width:auto; font-size:0.86rem;">
            <option value="all" <?= $filterStatus === 'all' ? 'selected' : ''; ?>><?= e(adminT('All Order Statuses', 'すべての注文ステータス')); ?></option>
            <?php
            $statuses = ['Order Received', 'Preparing', 'Ready for Pickup', 'Out for Delivery', 'Completed', 'Delivered', 'Cancelled'];
            foreach ($statuses as $stVal): ?>
                <option value="<?= e($stVal); ?>" <?= $filterStatus === $stVal ? 'selected' : ''; ?>><?= e(adminOrderStatusLabel($stVal)); ?></option>
            <?php endforeach; ?>
        </select>

        <button type="submit" class="btn btn-primary btn-sm"><?= e(adminT('Search / Filter', '検索・絞り込み')); ?></button>

        <?php if ($searchOrder !== '' || $filterPaymentStatus !== 'all' || $filterStatus !== 'all' || $viewTab !== 'all'): ?>
            <a href="orders.php" class="btn btn-secondary btn-sm"><?= e(adminT('Reset', 'リセット')); ?></a>
        <?php endif; ?>
    </form>

    <div style="overflow-x:auto;">
        <table class="admin-table">
            <thead>
                <tr>
                    <th><?= e(adminT('Order #', '注文番号')); ?></th>
                    <th><?= e(adminT('Order Date', '注文日時')); ?></th>
                    <th><?= e(adminT('Customer', 'お客様')); ?></th>
                    <th><?= e(adminT('Fulfillment', '受け取り方法')); ?></th>
                    <th><?= e(adminT('Payment Method', 'お支払い方法')); ?></th>
                    <th><?= e(adminT('Total Amount', '合計金額')); ?></th>
                    <th><?= e(adminT('Payment Status', 'お支払い状況')); ?></th>
                    <th><?= e(adminT('Order Status', '注文ステータス')); ?></th>
                    <th><?= e(adminT('Action', '操作')); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($orders)): ?>
                    <tr>
                        <td colspan="9" style="text-align:center; color:var(--color-secondary-text); padding:26px;">
                            <?= e(adminT('No orders match the current search or filter criteria.', '現在の検索・絞り込み条件に一致する注文はありません。')); ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($orders as $ord):
                        $fType = $ord['fulfillment_type'];
                        $sched = match($fType) {
                            'delivery' => trim(($ord['delivery_date'] ?? '') . ' ' . ($ord['delivery_time'] ?? '')),
                            'pickup' => trim(($ord['pickup_date'] ?? '') . ' ' . ($ord['pickup_time'] ?? '')),
                            default => adminT('In-store', '店内'),
                        };
                        $rowIsCashPending = (strtolower((string)$ord['payment_method']) === 'cash' && strtolower((string)$ord['payment_status']) === 'pending');
                        $rowPaidAt = !empty($ord['paid_at']) ? date('Y/m/d H:i', strtotime($ord['paid_at'])) : null;
                        $rowConfirmMsg = adminT(
                            'Confirm exact cash payment of ' . formatPrice($ord['grand_total']) . ' received for Order ' . $ord['order_number'] . '?',
                            '注文 ' . $ord['order_number'] . ' の現金 ' . formatPrice($ord['grand_total']) . ' を受領済みとして確定しますか？'
                        );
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
                                    <?= e(adminFulfillmentLabel($fType)); ?>
                                </span>
                                <div style="font-size:0.75rem; color:var(--color-secondary-text); margin-top:2px;"><?= e($sched); ?></div>
                            </td>
                            <td>
                                <strong><?= e(adminPaymentMethodLabel($ord['payment_method'], $ord['payment_provider'] ?? null)); ?></strong>
                            </td>
                            <td style="font-weight:700; color:var(--color-deep-plum); white-space:nowrap;">
                                <?= formatPrice($ord['grand_total']); ?>
                            </td>
                            <td>
                                <?= renderAdminPaymentStatusBadge($ord['payment_status'] ?? 'pending'); ?>
                                <?php if (strtolower((string)$ord['payment_status']) === 'paid' && $rowPaidAt): ?>
                                    <div style="font-size:0.72rem; color:#2E7D32; margin-top:3px; white-space:nowrap;">
                                        <?= e($rowPaidAt); ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td><?= renderAdminOrderStatusBadge($ord['status']); ?></td>
                            <td style="white-space:nowrap;">
                                <div style="display:flex; gap:6px; align-items:center;">
                                    <a href="<?= e(buildOrdersReturnUrl((int)$ord['id'], $viewTab, $filterStatus, $filterPaymentStatus, $searchOrder)); ?>" class="btn btn-secondary btn-sm" style="padding:4px 10px; font-size:0.75rem;">
                                        <?= e(adminT('Details', '詳細')); ?>
                                    </a>
                                    <?php if ($rowIsCashPending): ?>
                                        <form action="<?= e(buildOrdersReturnUrl(0, $viewTab, $filterStatus, $filterPaymentStatus, $searchOrder)); ?>" method="POST" style="margin:0; display:inline;"
                                              onsubmit="return confirm('<?= e($rowConfirmMsg); ?>');">
                                            <input type="hidden" name="action" value="mark_cash_paid">
                                            <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
                                            <input type="hidden" name="order_id" value="<?= $ord['id']; ?>">
                                            <button type="submit" class="btn btn-primary btn-sm" style="padding:4px 10px; font-size:0.75rem; background:#2E7D32; border-color:#2E7D32;">
                                                <?= e(adminT('Mark as Paid', '支払い済みにする')); ?>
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
