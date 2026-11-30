<?php
/**
 * Sweet Choice - Shopping Cart Page
 * Database-backed shopping cart with customization breakdown, quantity controls, and fee calculation.
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/pairings.php';
require_once __DIR__ . '/../includes/checkout.php';

$pdo = getDB();
$cartId = getOrCreateCartId($pdo);

// Handle POST actions: Add, Update, Remove
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $isAjax = (
        (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
        || (($_POST['ajax'] ?? '') === '1')
    );

    if ($action === 'add') {
        $productId = (int)($_POST['product_id'] ?? 0);
        $qty = max(1, (int)($_POST['quantity'] ?? 1));
        $customSelections = $_POST['custom'] ?? [];
        $isPairing = !empty($_POST['is_pairing']);
        $isSpecialOffer = !empty($_POST['is_special_offer']);
        $parentProductId = isset($_POST['parent_product_id']) ? (int)$_POST['parent_product_id'] : null;

        // Verify product exists and is available
        $prodStmt = $pdo->prepare("SELECT id, name_en, name_ja, price, stock, availability FROM products WHERE id = ?");
        $prodStmt->execute([$productId]);
        $prod = $prodStmt->fetch();

        if ($prod && $prod['availability'] !== 'sold_out' && (int)$prod['stock'] > 0) {
            // Process selected customizations
            $customSummary = [];
            $extraPricePerUnit = 0;

            if (!empty($customSelections) && is_array($customSelections)) {
                $placeholders = implode(',', array_fill(0, count($customSelections), '?'));
                $cStmt = $pdo->prepare("SELECT * FROM product_customizations WHERE id IN ($placeholders) AND product_id = ?");
                $cParams = array_values($customSelections);
                $cParams[] = $productId;
                $cStmt->execute($cParams);
                $selectedCustoms = $cStmt->fetchAll();

                foreach ($selectedCustoms as $c) {
                    $optName = isJapanese() ? $c['option_name_ja'] : $c['option_name_en'];
                    $grpName = isJapanese() ? $c['group_name_ja'] : $c['group_name_en'];
                    $customSummary[] = $grpName . ': ' . $optName . ($c['price_extra'] > 0 ? " (+¥{$c['price_extra']})" : "");
                    $extraPricePerUnit += (int)$c['price_extra'];
                }
            }

            $summaryStr = !empty($customSummary) ? implode(' | ', $customSummary) : null;

            // Calculate pairing or Smart Special Offer inventory discount eligibility server-side
            $discountPercent = 0;
            $discountAmount = 0;
            $pairingParentId = null;

            if ($isPairing) {
                $val = validatePairingEligibility($pdo, $parentProductId ?: $productId, $productId);
                if ($val['valid'] && $val['is_eligible']) {
                    $discountPercent = (int)$val['discount_percent'];
                    $discountAmount = (int)$val['discount_amount'];
                    $pairingParentId = $parentProductId ?: $productId;
                }
            } elseif ($isSpecialOffer) {
                $settings = getPairingSettings($pdo);
                $disc = calculateInventoryDiscount((int)$prod['price'], (int)$prod['stock'], $settings);
                if ($disc['is_eligible']) {
                    $discountPercent = (int)$disc['discount_percent'];
                    $discountAmount = (int)$disc['discount_amount'];
                }
            }

            // Check if identical item with same customizations and discount already exists in this cart
            $existingStmt = $pdo->prepare("SELECT id, quantity FROM cart_items 
                                           WHERE cart_id = ? AND product_id = ? 
                                             AND (customization_summary = ? OR (customization_summary IS NULL AND ? IS NULL))
                                             AND discount_amount = ?");
            $existingStmt->execute([$cartId, $productId, $summaryStr, $summaryStr, $discountAmount]);
            $existing = $existingStmt->fetch();

            if ($existing) {
                $newQty = min((int)$prod['stock'], $existing['quantity'] + $qty);
                $upd = $pdo->prepare("UPDATE cart_items SET quantity = ? WHERE id = ?");
                $upd->execute([$newQty, $existing['id']]);
            } else {
                $ins = $pdo->prepare("INSERT INTO cart_items (cart_id, product_id, quantity, customization_summary, customization_price, pairing_product_id, discount_percent, discount_amount, created_at) 
                                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
                $ins->execute([$cartId, $productId, min($qty, (int)$prod['stock']), $summaryStr, $extraPricePerUnit, $pairingParentId, $discountPercent, $discountAmount]);
            }

            $successMessage = $discountAmount > 0
                ? (isJapanese() ? '特別割引アイテムをカートに追加しました！' : 'Added to Cart Successfully! (Special discount applied)')
                : (isJapanese() ? 'カートに追加しました！' : 'Added to Cart Successfully!');

            if ($isAjax) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'success' => true,
                    'cart_count' => getCartItemCount($pdo),
                    'message' => $successMessage,
                    'product_name' => getLocalized($prod, 'name')
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            setFlash('success', $successMessage);
        } else {
            $errMessage = isJapanese() ? 'この商品は現在売り切れのため追加できません。' : 'This item is currently unavailable.';
            if ($isAjax) {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'cart_count' => getCartItemCount($pdo),
                    'message' => $errMessage
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
            setFlash('danger', $errMessage);
        }
        header("Location: cart.php");
        exit;
    }

    if ($action === 'update') {
        $itemId = (int)($_POST['item_id'] ?? 0);
        $newQty = max(1, (int)($_POST['quantity'] ?? 1));

        $upd = $pdo->prepare("UPDATE cart_items ci 
                              JOIN products p ON ci.product_id = p.id 
                              SET ci.quantity = LEAST(?, p.stock) 
                              WHERE ci.id = ? AND ci.cart_id = ?");
        $upd->execute([$newQty, $itemId, $cartId]);
        header("Location: cart.php");
        exit;
    }

    if ($action === 'remove') {
        $itemId = (int)($_POST['item_id'] ?? 0);
        $del = $pdo->prepare("DELETE FROM cart_items WHERE id = ? AND cart_id = ?");
        $del->execute([$itemId, $cartId]);
        setFlash('info', isJapanese() ? '商品をカートから削除しました。' : 'Item removed from your cart.');
        header("Location: cart.php");
        exit;
    }
}

// Revalidate all paired discounts in cart against live inventory before rendering
revalidateCartPairingDiscounts($pdo, $cartId);

// Fetch all cart items with product details and paired parent details
$cartItemsStmt = $pdo->prepare("SELECT ci.*, p.name_en, p.name_ja, p.price, p.image, p.stock, p.availability, 
                                       c.name_en AS category_name_en, c.name_ja AS category_name_ja,
                                       parent_p.name_en AS parent_name_en, parent_p.name_ja AS parent_name_ja
                                FROM cart_items ci 
                                JOIN products p ON ci.product_id = p.id 
                                JOIN categories c ON p.category_id = c.id 
                                LEFT JOIN products parent_p ON ci.pairing_product_id = parent_p.id
                                WHERE ci.cart_id = ? 
                                ORDER BY ci.id DESC");
$cartItemsStmt->execute([$cartId]);
$items = $cartItemsStmt->fetchAll();

// Calculate subtotal, pairing discount savings, customization total, and service fee
$productSubtotal = 0;
$pairingDiscountTotal = 0;
$customizationTotal = 0;

foreach ($items as $item) {
    $qty = (int)$item['quantity'];
    $productSubtotal += ((int)$item['price'] * $qty);
    $pairingDiscountTotal += ((int)($item['discount_amount'] ?? 0) * $qty);
    $customizationTotal += ((int)$item['customization_price'] * $qty);
}

$effectiveProductSubtotal = max(0, $productSubtotal - $pairingDiscountTotal);
$grandTotal = $effectiveProductSubtotal + $customizationTotal;

$pageTitle = __('cart_title', 'Shopping Cart');
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container checkout-page-wrap">
    <div class="checkout-page-header">
        <div>
            <span class="section-tag"><?= e(__('nav_cart', 'Cart')); ?></span>
            <h1 class="section-title checkout-page-title"><?= e(__('cart_title', 'Shopping Cart')); ?></h1>
        </div>
    </div>

    <?php if (empty($items)): ?>
        <div style="background:#FFFFFF; border:1px solid var(--color-border); border-radius:var(--radius-md); padding:60px 20px; text-align:center; box-shadow:var(--shadow-sm);">
            <div style="font-size:3.5rem; margin-bottom:16px;">🧁</div>
            <h2><?= e(__('cart_empty', 'Your dessert cart is empty.')); ?></h2>
            <p style="color:var(--color-secondary-text); margin:12px 0 24px 0;">
                <?= isJapanese() ? '職人が丹精込めて作ったできたてスイーツをぜひご覧ください。' : 'Discover artisanal Japanese confections fresh from our Tokyo boutique.'; ?>
            </p>
            <a href="category.php" class="btn btn-primary btn-lg"><?= e(__('cart_empty_cta', 'Discover delicious treats now')); ?> &rarr;</a>
        </div>
    <?php else: ?>
        <div class="cart-layout">
            <!-- Items Table -->
            <div class="cart-table-wrapper">
                <div class="cart-table-scroll">
                <table class="cart-table">
                    <thead>
                        <tr>
                            <th><?= e(__('item', 'Item')); ?></th>
                            <th class="col-price"><?= e(__('price', 'Price')); ?></th>
                            <th class="col-qty"><?= e(__('quantity', 'Quantity')); ?></th>
                            <th class="col-subtotal"><?= e(__('subtotal', 'Subtotal')); ?></th>
                            <th class="col-remove"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item): 
                            $unitDisc = (int)($item['discount_amount'] ?? 0);
                            $unitFinalBase = max(0, (int)$item['price'] - $unitDisc);
                            $unitTotal = $unitFinalBase + (int)$item['customization_price'];
                            $lineSubtotal = $unitTotal * (int)$item['quantity'];
                        ?>
                            <tr>
                                <td>
                                    <div class="cart-product-cell">
                                        <img src="../uploads/products/<?= e($item['image']); ?>" alt="<?= e(getLocalized($item, 'name')); ?>" class="cart-item-thumb" onerror="this.src='../assets/images/logo_banner.jpg'">
                                        <div>
                                            <div class="cart-item-title">
                                                <a href="product.php?id=<?= $item['product_id']; ?>"><?= e(getLocalized($item, 'name')); ?></a>
                                            </div>
                                            <?php if (!empty($item['pairing_product_id'])): ?>
                                                <div style="margin-top:4px;">
                                                    <span class="badge" style="background:#FFE6EB; color:#C44569; font-size:0.72rem; padding:2px 8px; font-weight:700;">
                                                        🌸 <?= e(__('pairing_section_badge', 'PERFECT PAIRING')); ?>
                                                        <?php if (!empty($item['parent_name_en'])): ?>
                                                            (<?= isJapanese() ? e($item['parent_name_ja']) . 'とセット' : 'with ' . e($item['parent_name_en']); ?>)
                                                        <?php endif; ?>
                                                    </span>
                                                </div>
                                            <?php elseif ($unitDisc > 0): ?>
                                                <div style="margin-top:4px;">
                                                    <span class="badge" style="background:#FFE6EB; color:#C44569; font-size:0.72rem; padding:2px 8px; font-weight:700;">
                                                        ✨ <?= e(__('special_offers_badge', 'Smart Offer')); ?> (-<?= (int)$item['discount_percent']; ?>% OFF)
                                                    </span>
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($item['customization_summary'])): ?>
                                                <div class="cart-item-custom-list">
                                                    <?= e($item['customization_summary']); ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <?php if ($unitDisc > 0): ?>
                                        <div style="font-size:0.8rem; text-decoration:line-through; color:var(--color-secondary-text);">
                                            <?= formatPrice($item['price']); ?>
                                        </div>
                                        <div style="font-weight:700; color:#D6336C; font-size:1.05rem;">
                                            <?= formatPrice($unitFinalBase); ?>
                                        </div>
                                        <div style="font-size:0.75rem; color:#2E7D32; font-weight:600;">
                                            -<?= formatPrice($unitDisc); ?> (<?= (int)$item['discount_percent']; ?>% OFF)
                                        </div>
                                    <?php else: ?>
                                        <div><?= formatPrice($item['price']); ?></div>
                                    <?php endif; ?>
                                    <?php if ($item['customization_price'] > 0): ?>
                                        <div style="font-size:0.8rem; color:var(--color-deep-plum);">+<?= formatPrice($item['customization_price']); ?> (opt)</div>
                                    <?php endif; ?>
                                </td>
                                <td class="col-qty">
                                    <form action="cart.php" method="POST" style="display:inline-flex; align-items:center; margin:0;">
                                        <input type="hidden" name="action" value="update">
                                        <input type="hidden" name="item_id" value="<?= $item['id']; ?>">
                                        <div class="qty-control cart-qty-control">
                                            <button type="button" class="qty-btn qty-minus" aria-label="Decrease">&minus;</button>
                                            <input type="number" name="quantity" value="<?= $item['quantity']; ?>" min="1" max="<?= $item['stock']; ?>" class="qty-input" onchange="this.form.submit();">
                                            <button type="button" class="qty-btn qty-plus" aria-label="Increase">+</button>
                                        </div>
                                    </form>
                                </td>
                                <td class="col-subtotal cart-line-subtotal">
                                    <?= formatPrice($lineSubtotal); ?>
                                </td>
                                <td class="col-remove">
                                    <form action="cart.php" method="POST" onsubmit="return confirm('<?= e(__('cart_remove_confirm', 'Remove this item from your cart?')); ?>');" style="margin:0;">
                                        <input type="hidden" name="action" value="remove">
                                        <input type="hidden" name="item_id" value="<?= $item['id']; ?>">
                                        <button type="submit" class="cart-remove-btn" title="Remove" aria-label="Remove">✕</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>

                <div class="cart-table-footer">
                    <a href="category.php" class="btn btn-secondary btn-sm">&larr; <?= e(__('continue_shopping', 'Continue Shopping')); ?></a>
                    <div class="cart-delivery-tip">
                        🌸 <?= e(__('free_delivery_tip', 'Distance tiers: 0-3km: ¥300 | 3-5km: ¥500 | 5-10km: ¥800')); ?>
                    </div>
                </div>
            </div>

            <!-- Order Summary Card -->
            <div class="summary-card">
                <h3 class="summary-title"><?= e(__('order_summary', 'Order Summary')); ?></h3>

                <div class="summary-row">
                    <span><?= e(__('product_subtotal', 'Product Subtotal')); ?>:</span>
                    <span><?= formatPrice($productSubtotal); ?></span>
                </div>

                <?php if ($pairingDiscountTotal > 0): ?>
                    <div class="summary-row" style="color:#2E7D32; font-weight:600;">
                        <span>🌸 <?= e(__('pairing_cart_discount_label', 'Pairing Discount')); ?>:</span>
                        <span>-<?= formatPrice($pairingDiscountTotal); ?></span>
                    </div>
                <?php endif; ?>

                <?php if ($customizationTotal > 0): ?>
                    <div class="summary-row">
                        <span><?= e(__('customization_fees', 'Customization Fees')); ?>:</span>
                        <span><?= formatPrice($customizationTotal); ?></span>
                    </div>
                <?php endif; ?>

                <div class="summary-row" style="color:var(--color-secondary-text); font-size:0.85rem;">
                    <span><?= e(__('delivery_fee', 'Delivery Fee')); ?>:</span>
                    <span><?= isJapanese() ? '注文手続き時に計算' : 'Calculated at checkout'; ?></span>
                </div>

                <div class="summary-row grand-total-row">
                    <span><?= e(__('grand_total', 'Subtotal Preview')); ?>:</span>
                    <span><?= formatPrice($grandTotal); ?></span>
                </div>

                <?php
                    $eligPct = min(100, (int)round(($productSubtotal / MINIGAME_MIN_SUBTOTAL) * 100));
                ?>
                <?php if ($productSubtotal >= MINIGAME_MIN_SUBTOTAL): ?>
                    <div class="cart-minigame-banner is-eligible">
                        <div class="cart-mg-header">
                            <span>🎮 <strong><?= e(__('minigame_qualified_msg', 'Your order qualifies for the mini-game!')); ?></strong></span>
                        </div>
                        <div class="cart-mg-progress"><div class="cart-mg-progress-fill" style="width:100%;"></div></div>
                        <p class="cart-mg-desc"><?= e(__('cart_minigame_eligible_hint', 'Play Sweet Run during checkout for a chance to earn a ¥200 discount.')); ?></p>
                    </div>
                <?php else: ?>
                    <div class="cart-minigame-banner is-pending">
                        <div class="cart-mg-header">
                            <span>🎮 <?= e(sprintf(__('cart_minigame_need_more_hint', 'Add %s more in products to unlock the Sweet Run Mini-Game for a ¥200 discount!'), formatPrice(MINIGAME_MIN_SUBTOTAL - $productSubtotal))); ?></span>
                        </div>
                        <div class="cart-mg-progress"><div class="cart-mg-progress-fill" style="width:<?= $eligPct; ?>%;"></div></div>
                        <div class="cart-mg-note"><?= e(__('cart_subtotal_note', 'Only product prices × quantities count toward the ¥3,000 mini-game minimum.')); ?></div>
                    </div>
                <?php endif; ?>

                <div style="margin-top:20px;">
                    <a href="checkout-start.php" class="btn btn-primary btn-block btn-lg">
                        <?= e(__('proceed_to_checkout', 'Proceed to Checkout')); ?> &rarr;
                    </a>
                </div>

                <p style="font-size:0.75rem; text-align:center; color:var(--color-secondary-text); margin-top:14px;">
                    <?= e(__('all_prices_jpy', 'All prices in Japanese Yen (¥ / JPY) including tax.')); ?>
                </p>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
