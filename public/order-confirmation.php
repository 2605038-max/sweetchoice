<?php
/**
 * Sweet Choice - Order Confirmation (Pending) & Official Payment Receipt (Paid) Page
 *
 * Strictly separates unpaid Order Confirmation from Official Payment Receipt based on
 * the live `orders.payment_status` column in MySQL:
 *
 *  A. While payment_status = 'pending' (e.g. Cash on Counter before staff verification):
 *     - Displays ORDER CONFIRMATION (never "OFFICIAL ORDER RECEIPT").
 *     - Shows ORDER RECEIVED, UNPAID / PAYMENT PENDING – PLEASE PAY AT COUNTER, and Total Amount Due.
 *     - Offers "Print Order Confirmation" and "Download Order Confirmation" (never "Print Receipt").
 *     - Never displays wording suggesting payment is completed.
 *
 *  B. Once staff confirms payment (payment_status = 'paid'):
 *     - Automatically switches to OFFICIAL PAYMENT RECEIPT.
 *     - Displays PAID, PAYMENT COMPLETED, actual payment confirmation date/time, and payment method.
 *     - Unlocks "Print Receipt" and "Download Receipt PDF".
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/checkout.php';

$pdo = getDB();
ensureOrderPaymentColumns($pdo);

$orderNumber = trim($_GET['order'] ?? '');

if ($orderNumber === '') {
    header('Location: index.php');
    exit;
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
    header('Location: index.php');
    exit;
}

// Strict Ownership / Staff Authorization Verification
if (!canAccessOrderReceipt($order)) {
    setFlash('info', __('order_access_denied', 'Please log in to view this order.'));
    $_SESSION['intended_redirect'] = 'order-confirmation.php?order=' . urlencode($orderNumber);
    header('Location: login.php');
    exit;
}

// Fetch order items (with localized product names when product still exists)
$itemsStmt = $pdo->prepare("
    SELECT oi.*, p.image, p.name_en AS prod_name_en, p.name_ja AS prod_name_ja
    FROM order_items oi
    LEFT JOIN products p ON oi.product_id = p.id
    WHERE oi.order_id = ?
    ORDER BY oi.id ASC
");
$itemsStmt->execute([$order['id']]);
$orderItems = $itemsStmt->fetchAll();

// Retrieve actual customer details strictly from order record (fallback only to non-admin customer profile)
$isCustomerAccount = (($order['account_role'] ?? '') !== 'admin');
$customerDisplayName  = trim((string)($order['customer_name'] ?? ''));
$customerDisplayPhone = trim((string)($order['customer_phone'] ?? ''));
$customerDisplayEmail = trim((string)($order['customer_email'] ?? ''));
if ($customerDisplayName === '' && $isCustomerAccount)  $customerDisplayName  = trim((string)($order['account_name'] ?? ''));
if ($customerDisplayPhone === '' && $isCustomerAccount) $customerDisplayPhone = trim((string)($order['account_phone'] ?? ''));
if ($customerDisplayEmail === '' && $isCustomerAccount) $customerDisplayEmail = trim((string)($order['account_email'] ?? ''));

// Live Payment State derived strictly from database (never assumed paid for cash)
$isPaid = (strtolower((string)$order['payment_status']) === 'paid');
$paidAtFormatted = !empty($order['paid_at']) ? date('Y/m/d H:i', strtotime($order['paid_at'])) : null;
$confirmedByName = trim((string)($order['confirmed_by_name'] ?? ''));

$paymentMethodDisplay = formatPaymentMethodLabel($order['payment_method'], $order['payment_provider'] ?? null);
$paymentStatusText = $isPaid
    ? __('order_payment_status_paid', 'Paid')
    : __('order_payment_status_pending', 'Pending');

$pairingDiscountTotal = (int)($order['pairing_discount_total'] ?? 0);
$gameDiscountTotal = (int)($order['game_discount_total'] ?? 0);
$eligibleProductSubtotal = (int)$order['subtotal'] + $pairingDiscountTotal;

$shopAddress = getShopSetting($pdo, 'shop_address', 'Ginza 4-2-11, Chuo-ku, Tokyo 104-0061, Japan');
$shopPhone   = getShopSetting($pdo, 'shop_phone', '+81 3-5555-0199');
$shopHours   = getShopSetting($pdo, 'business_hours_display', 'Mon - Sun: 10:00 AM - 8:00 PM');

$docHeading = $isPaid
    ? __('official_receipt_heading', 'OFFICIAL PAYMENT RECEIPT')
    : __('order_confirmation_heading', 'ORDER CONFIRMATION');
$printBtnLabel = $isPaid
    ? __('receipt_print_btn', 'Print Receipt')
    : __('order_confirmation_print_btn', 'Print Order Confirmation');
$downloadBtnLabel = $isPaid
    ? __('receipt_download_pdf_btn', 'Download Receipt PDF')
    : __('order_confirmation_download_btn', 'Download Order Confirmation');

$pageTitle = $docHeading . ' - ' . $order['order_number'];
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container checkout-page-wrap">
    <div class="confirmation-content-wrap">

    <!-- Top Summary Banner (Screen Only) -->
    <div class="receipt-hero-card no-print" style="background:#FFFFFF; border:1px solid var(--color-border); border-radius:var(--radius-lg); padding:34px 30px; box-shadow:var(--shadow-md); text-align:center; margin-bottom:28px;">
        <div style="width:64px; height:64px; background:<?= $isPaid ? '#EBF7E7' : '#FFF4E0'; ?>; color:<?= $isPaid ? '#265B1D' : '#8A5616'; ?>; border:1px solid <?= $isPaid ? '#B8E4AE' : '#E8C68E'; ?>; border-radius:50%; display:inline-flex; align-items:center; justify-content:center; font-size:1.7rem; font-weight:700; margin-bottom:14px;">
            <?= $isPaid ? '✓' : '!'; ?>
        </div>

        <h1 style="font-size:1.95rem; margin-bottom:8px; letter-spacing:0.03em;">
            <?= e($docHeading); ?>
        </h1>

        <?php if (!$isPaid): ?>
            <div style="font-size:0.95rem; font-weight:800; color:#8A5616; letter-spacing:0.05em; margin-bottom:8px;">
                <?= e(__('payment_pending_banner_title', 'PAYMENT PENDING – PLEASE PAY AT COUNTER')); ?>
            </div>
            <p style="color:#5F4324; font-size:0.98rem; max-width:620px; margin:0 auto 18px auto; font-weight:500;">
                <?= e(__('cash_order_received_msg', 'Your order has been received successfully. Please pay at the counter when you visit our café.')); ?>
            </p>
        <?php else: ?>
            <div style="font-size:0.95rem; font-weight:800; color:#265B1D; letter-spacing:0.05em; margin-bottom:8px;">
                <?= e(__('payment_completed_title', 'PAYMENT COMPLETED')); ?>
            </div>
            <p style="color:var(--color-secondary-text); font-size:0.98rem; max-width:620px; margin:0 auto 18px auto;">
                <?= e(__('cash_payment_completed_msg', 'Thank you! Your payment has been confirmed and recorded.')); ?>
            </p>
        <?php endif; ?>

        <div style="display:inline-flex; gap:12px; align-items:center; flex-wrap:wrap; justify-content:center; background:#FAF6F7; padding:12px 22px; border-radius:var(--radius-full); border:1px solid var(--color-dusty-rose);">
            <span><strong><?= e(__('order_number', 'Order Number')); ?>:</strong> <code style="font-size:1.05rem; color:var(--color-deep-plum); font-weight:700;"><?= e($order['order_number']); ?></code></span>
            <span>&bull;</span>
            <span><?= renderOrderStatusBadge($order['status']); ?></span>
            <span>&bull;</span>
            <span><?= renderPaymentStatusBadge($order['payment_status']); ?></span>
            <?php if (!$isPaid): ?>
                <span class="badge badge-payment-pending"><?= e(__('payment_badge_unpaid', 'UNPAID')); ?></span>
            <?php endif; ?>
            <?php if ($gameDiscountTotal > 0): ?>
                <span>&bull;</span>
                <span class="badge" style="background:#EDF9EA; color:#265B1D; border:1px solid #B8E4AE;"><?= e(__('order_minigame_discount_badge', 'Sweet Run -¥200')); ?></span>
            <?php endif; ?>
        </div>

        <!-- Context-Aware Print & Download Actions -->
        <div class="receipt-action-bar">
            <button type="button" class="btn btn-secondary" onclick="window.print();">
                <?= e($printBtnLabel); ?>
            </button>
            <a href="receipt-pdf.php?order=<?= urlencode($order['order_number']); ?>" class="btn btn-primary">
                <?= e($downloadBtnLabel); ?>
            </a>
        </div>
    </div>

    <!-- Printable Document Sheet -->
    <article class="receipt-sheet" id="official-document" data-document-type="<?= $isPaid ? 'official_receipt' : 'order_confirmation'; ?>">
        <!-- Branded Document Header -->
        <div class="receipt-sheet-header">
            <div class="receipt-brand-block">
                <div class="receipt-brand-lockup">
                    <span class="receipt-brand-seal" aria-hidden="true">S&middot;C</span>
                    <div>
                        <div class="receipt-brand-name">SWEET CHOICE</div>
                        <div class="receipt-brand-sub">
                            ATELIER GINZA TOKYO &mdash; <?= e($docHeading); ?>
                        </div>
                    </div>
                </div>
                <div class="receipt-shop-meta">
                    <?= e($shopAddress); ?> &middot; Tel: <?= e($shopPhone); ?>
                </div>
            </div>

            <div class="receipt-stamp <?= $isPaid ? 'is-paid' : 'is-pending'; ?>">
                <?php if ($isPaid): ?>
                    <div class="receipt-stamp-title"><?= e(__('payment_badge_paid', 'PAID')); ?></div>
                    <div class="receipt-stamp-sub"><?= e(__('payment_completed_title', 'PAYMENT COMPLETED')); ?></div>
                <?php else: ?>
                    <div class="receipt-stamp-title"><?= e(__('payment_badge_unpaid', 'UNPAID')); ?></div>
                    <div class="receipt-stamp-sub"><?= e(__('payment_badge_pending', 'PAYMENT PENDING')); ?></div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Live Payment Status Panel (A: Pending Order Confirmation / B: Paid Official Receipt) -->
        <?php if (!$isPaid): ?>
            <div class="receipt-status-panel is-pending" data-payment-state="pending">
                <div class="receipt-status-panel-main">
                    <div class="receipt-status-heading">
                        <?= e(__('payment_pending_banner_title', 'PAYMENT PENDING – PLEASE PAY AT COUNTER')); ?>
                    </div>
                    <p class="receipt-status-copy">
                        <?= e(__('cash_order_received_msg', 'Your order has been received successfully. Please pay at the counter when you visit our café.')); ?>
                    </p>
                    <p class="receipt-status-note">
                        <?= e(__('cash_pay_counter_reminder', 'This document is an Order Confirmation (UNPAID), not an official paid receipt. Please present this Order Number at our Ginza Boutique Café counter and pay in cash. Your official payment receipt will unlock automatically once staff confirms payment.')); ?>
                    </p>
                </div>
                <div class="receipt-amount-due-box">
                    <span class="receipt-amount-due-label"><?= e(__('payment_amount_due_label', 'Total Amount Due')); ?> (<?= e(__('payment_badge_unpaid', 'UNPAID')); ?>)</span>
                    <strong class="receipt-amount-due-val"><?= formatPrice($order['grand_total']); ?></strong>
                </div>
            </div>
        <?php else: ?>
            <div class="receipt-status-panel is-paid" data-payment-state="paid">
                <div class="receipt-status-panel-main">
                    <div class="receipt-status-heading">
                        <?= e(__('payment_completed_title', 'PAYMENT COMPLETED')); ?>
                    </div>
                    <p class="receipt-status-copy">
                        <?= e(__('cash_payment_completed_msg', 'Thank you! Your payment has been confirmed and recorded.')); ?>
                    </p>
                    <div class="receipt-paid-meta">
                        <span>
                            <strong><?= e(__('payment_confirmed_at_label', 'Payment Confirmed At')); ?>:</strong>
                            <?= e($paidAtFormatted ?: date('Y/m/d H:i', strtotime($order['created_at']))); ?>
                        </span>
                        <span>&bull;</span>
                        <span>
                            <strong><?= e(__('payment_section', 'Payment Method')); ?>:</strong>
                            <?= e($paymentMethodDisplay); ?>
                        </span>
                        <?php if ($confirmedByName !== ''): ?>
                            <span>&bull;</span>
                            <span>
                                <strong><?= e(__('payment_confirmed_by_label', 'Confirmed By')); ?>:</strong>
                                <?= e($confirmedByName); ?>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="receipt-amount-due-box is-paid">
                    <span class="receipt-amount-due-label"><?= e(__('payment_badge_paid', 'PAID')); ?></span>
                    <strong class="receipt-amount-due-val"><?= formatPrice($order['grand_total']); ?></strong>
                </div>
            </div>
        <?php endif; ?>

        <!-- Fulfillment & Customer / Payment Info Grid -->
        <?php
            $fType = $order['fulfillment_type'];
            $fHeading = match($fType) {
                'dine_in' => __('dine_in_details', 'Dine-in Details'),
                'delivery' => __('delivery_details', 'Delivery Details'),
                default => __('pickup_details', 'Pickup Details'),
            };
        ?>
        <div class="form-row receipt-info-grid">
            <div class="receipt-info-box">
                <h4 class="receipt-info-heading"><?= e($fHeading); ?></h4>
                <p><strong><?= e(__('order_number', 'Order Number')); ?>:</strong> <code><?= e($order['order_number']); ?></code></p>
                <p><strong><?= e(__('order_date_label', 'Order Date')); ?>:</strong> <?= date('Y/m/d H:i', strtotime($order['created_at'])); ?></p>
                <p><strong><?= e(__('fulfillment_type', 'Method')); ?>:</strong> <?= e(formatFulfillmentLabel($fType)); ?></p>
                <p><strong><?= e(__('order_status', 'Order Status')); ?>:</strong> <?= renderOrderStatusBadge($order['status']); ?></p>
                <?php if ($fType === 'pickup'): ?>
                    <p>
                        <strong><?= e(__('scheduled_time', 'Scheduled Time')); ?>:</strong>
                        <?= e($order['pickup_date'] . ' (' . $order['pickup_time'] . ')'); ?>
                    </p>
                    <p><strong><?= e(__('order_boutique_address_label', 'Boutique Address')); ?>:</strong> <?= e($shopAddress); ?></p>
                <?php elseif ($fType === 'delivery'): ?>
                    <p>
                        <strong><?= e(__('scheduled_time', 'Scheduled Time')); ?>:</strong>
                        <?= e($order['delivery_date'] . ' (' . $order['delivery_time'] . ')'); ?>
                    </p>
                    <p><strong><?= e(__('street_address', 'Address')); ?>:</strong> <?= e($order['address']); ?> <?= e($order['apartment']); ?> (〒<?= e($order['postal_code']); ?>)</p>
                <?php else: ?>
                    <p><strong><?= e(__('order_boutique_address_label', 'Boutique Café')); ?>:</strong> <?= e($shopAddress); ?></p>
                <?php endif; ?>
            </div>

            <div class="receipt-info-box">
                <h4 class="receipt-info-heading"><?= e(__('customer_info', 'Customer & Payment Details')); ?></h4>
                <p><strong><?= e(__('full_name', 'Customer Name')); ?>:</strong> <?= e($customerDisplayName); ?></p>
                <p><strong><?= e(__('phone_number', 'Phone')); ?>:</strong> <?= e($customerDisplayPhone); ?></p>
                <p><strong><?= e(__('email_address', 'Email')); ?>:</strong> <?= e($customerDisplayEmail); ?></p>
                <p><strong><?= e(__('payment_section', 'Payment Method')); ?>:</strong> <?= e($paymentMethodDisplay); ?></p>
                <p>
                    <strong><?= e(__('payment_status_label', 'Payment Status')); ?>:</strong>
                    <?= e($paymentStatusText); ?>
                    <span style="margin-left:6px;"><?= renderPaymentStatusBadge($order['payment_status']); ?></span>
                </p>
                <?php if ($isPaid && $paidAtFormatted): ?>
                    <p><strong><?= e(__('payment_confirmed_at_label', 'Payment Confirmed At')); ?>:</strong> <?= e($paidAtFormatted); ?></p>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!empty($order['notes'])): ?>
            <div style="background:#FFF9F6; padding:12px 16px; border-radius:var(--radius-sm); border-left:3px solid var(--color-warning); margin:0 32px 22px 32px; font-size:0.9rem;">
                <strong><?= e(__('order_notes', 'Order Notes')); ?>:</strong> <?= e($order['notes']); ?>
            </div>
        <?php endif; ?>

        <!-- Itemized Order Table -->
        <table class="cart-table receipt-items-table" style="margin-bottom:24px;">
            <thead>
                <tr>
                    <th><?= e(__('item', 'Item')); ?></th>
                    <th style="text-align:center;"><?= e(__('quantity', 'Quantity')); ?></th>
                    <th style="text-align:right;"><?= e(__('price', 'Unit Price')); ?></th>
                    <th style="text-align:right;"><?= e(__('subtotal', 'Total')); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($orderItems as $item):
                    $displayName = isJapanese()
                        ? (!empty($item['prod_name_ja']) ? $item['prod_name_ja'] : $item['product_name'])
                        : (!empty($item['prod_name_en']) ? $item['prod_name_en'] : $item['product_name']);
                    $hadSalePrice = !empty($item['original_price']) && (int)$item['original_price'] > (int)$item['price'];
                    $hadBundleDisc = !empty($item['discount_amount']) && (int)$item['discount_amount'] > 0;
                ?>
                    <tr>
                        <td>
                            <strong><?= e($displayName); ?></strong>
                            <?php if ($hadSalePrice): ?>
                                <span class="badge badge-discount" style="font-size:0.68rem; padding:1px 6px; margin-left:4px;">
                                    <?= e(__('special_offer_badge_short', 'SPECIAL OFFER')); ?>
                                </span>
                            <?php endif; ?>
                            <?php if ($hadBundleDisc): ?>
                                <span class="badge" style="background:#FFE6EB; color:#C44569; font-size:0.7rem; padding:1px 6px; margin-left:4px;">
                                    <?= e(__('pairing_discount_applied', 'Bundle discount applied')); ?> (-<?= formatPrice($item['discount_amount']); ?>)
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
                            <?php if ($hadSalePrice): ?>
                                <span style="text-decoration:line-through; font-size:0.8rem; color:var(--color-secondary-text); margin-right:4px;">
                                    <?= formatPrice($item['original_price']); ?>
                                </span>
                            <?php endif; ?>
                            <?= formatPrice((int)$item['price'] + (int)$item['customization_price']); ?>
                        </td>
                        <td style="text-align:right; font-weight:700; color:var(--color-deep-plum);">
                            <?= formatPrice($item['subtotal']); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <!-- Totals Breakdown -->
        <div class="receipt-totals-box">
            <div class="summary-row">
                <span><?= e(__('checkout_eligible_subtotal', 'Eligible Product Subtotal')); ?>:</span>
                <span><?= formatPrice($eligibleProductSubtotal); ?></span>
            </div>
            <?php if ((int)$order['customization_total'] > 0): ?>
                <div class="summary-row">
                    <span><?= e(__('customization_fees', 'Customization Fees')); ?>:</span>
                    <span><?= formatPrice($order['customization_total']); ?></span>
                </div>
            <?php endif; ?>
            <?php if ($pairingDiscountTotal > 0): ?>
                <div class="summary-row" style="color:#2E7D32; font-weight:600;">
                    <span><?= e(__('checkout_other_promotions', 'Pairing Promotions')); ?>:</span>
                    <span>-<?= formatPrice($pairingDiscountTotal); ?></span>
                </div>
            <?php endif; ?>
            <?php if ($gameDiscountTotal > 0): ?>
                <div class="summary-row" style="color:#2E7D32; font-weight:700;">
                    <span><?= e(__('checkout_minigame_discount', 'Mini-Game Discount')); ?>:</span>
                    <span>-<?= formatPrice($gameDiscountTotal); ?></span>
                </div>
            <?php endif; ?>
            <?php if ((int)$order['delivery_fee'] > 0): ?>
                <div class="summary-row">
                    <span><?= e(__('delivery_fee', 'Delivery Fee')); ?>:</span>
                    <span><?= formatPrice($order['delivery_fee']); ?></span>
                </div>
            <?php endif; ?>
            <?php if ((int)$order['service_fee'] > 0): ?>
                <div class="summary-row">
                    <span><?= e(__('service_fee', 'Service Fee')); ?>:</span>
                    <span><?= formatPrice($order['service_fee']); ?></span>
                </div>
            <?php endif; ?>
            <div class="summary-row grand-total-row">
                <span><?= $isPaid ? e(__('checkout_final_amount', 'Total Paid')) : e(__('payment_amount_due_label', 'Total Amount Due')); ?>:</span>
                <span><?= formatPrice($order['grand_total']); ?></span>
            </div>
        </div>

        <div class="receipt-sheet-footer">
            <span>Sweet Choice Ginza Boutique Café &middot; <?= e($shopHours); ?></span>
            <span>
                <?= $isPaid
                    ? e(__('all_prices_jpy', 'All prices in Japanese Yen (¥ / JPY) including tax.'))
                    : e(isJapanese() ? '※ 未払いの注文確認書です（公式領収書はお支払い確認後に発行されます）' : 'Order Confirmation (UNPAID) — Official payment receipt is issued after counter payment.'); ?>
            </span>
        </div>
    </article>

    <!-- Bottom Navigation Actions (Hidden when printing) -->
    <div class="no-print" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px; margin-top:26px;">
        <a href="category.php" class="btn btn-secondary">&larr; <?= e(__('continue_shopping', 'Continue Shopping')); ?></a>
        <div style="display:flex; gap:10px; flex-wrap:wrap;">
            <button type="button" class="btn btn-secondary" onclick="window.print();">
                <?= e($printBtnLabel); ?>
            </button>
            <a href="receipt-pdf.php?order=<?= urlencode($order['order_number']); ?>" class="btn btn-secondary">
                <?= e($downloadBtnLabel); ?>
            </a>
            <a href="orders.php" class="btn btn-primary"><?= e(__('my_orders', 'My Orders')); ?> &rarr;</a>
        </div>
    </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
