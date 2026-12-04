<?php
/**
 * Sweet Choice - Shopping Cart Page
 * Database-backed shopping cart using the single shared product pricing source
 * and strict Cake + Drink Pairing Bundle Discount engine.
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/pairings.php';
require_once __DIR__ . '/../includes/checkout.php';

$pdo = getDB();
$cartId = getOrCreateCartId($pdo);

/**
 * Helper: insert or increment a product in the active cart without creating duplicate rows.
 */
function addSingleProductToCart(PDO $pdo, int $cartId, int $productId, int $qty = 1, array $customSelections = []): bool {
    $prodStmt = $pdo->prepare("SELECT id, name_en, name_ja, price, stock, availability FROM products WHERE id = ?");
    $prodStmt->execute([$productId]);
    $prod = $prodStmt->fetch();

    if (!$prod || $prod['availability'] === 'sold_out' || (int)$prod['stock'] <= 0) {
        return false;
    }

    $qty = max(1, $qty);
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

    // Merge with existing cart row matching same product + same customization (never split by discount)
    $existingStmt = $pdo->prepare("
        SELECT id, quantity FROM cart_items
        WHERE cart_id = ? AND product_id = ?
          AND (customization_summary = ? OR (customization_summary IS NULL AND ? IS NULL))
        LIMIT 1
    ");
    $existingStmt->execute([$cartId, $productId, $summaryStr, $summaryStr]);
    $existing = $existingStmt->fetch();

    if ($existing) {
        $newQty = min((int)$prod['stock'], (int)$existing['quantity'] + $qty);
        $upd = $pdo->prepare("UPDATE cart_items SET quantity = ? WHERE id = ?");
        $upd->execute([$newQty, $existing['id']]);
    } else {
        $ins = $pdo->prepare("
            INSERT INTO cart_items (cart_id, product_id, quantity, customization_summary, customization_price, pairing_product_id, discount_percent, discount_amount, created_at)
            VALUES (?, ?, ?, ?, ?, NULL, 0, 0, NOW())
        ");
        $ins->execute([$cartId, $productId, min($qty, (int)$prod['stock']), $summaryStr, $extraPricePerUnit]);
    }

    return true;
}

// Handle POST actions: Add, Add Bundle (Both), Update, Remove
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

        if (addSingleProductToCart($pdo, $cartId, $productId, $qty, is_array($customSelections) ? $customSelections : [])) {
            // Re-evaluate strict cart bundles (discount applies ONLY if BOTH paired items are now in cart)
            $bundleEval = revalidateCartPairingDiscounts($pdo, $cartId);
            $successMessage = ($bundleEval['total_bundle_discount'] > 0)
                ? (isJapanese()
                    ? 'カートに追加しました！ペアリングセット割引が自動適用されています。'
                    : 'Added to Cart Successfully! Pairing bundle discount is active.')
                : (isJapanese() ? 'カートに追加しました！' : 'Added to Cart Successfully!');

            if ($isAjax) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'success' => true,
                    'cart_count' => getCartItemCount($pdo),
                    'message' => $successMessage
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            setFlash('success', $successMessage);
        } else {
            $errMessage = isJapanese() ? '現在この商品は在庫切れのため追加できません。' : 'This product is currently out of stock.';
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
            setFlash('warning', $errMessage);
        }
        header("Location: cart.php");
        exit;
    }

    if ($action === 'add_bundle') {
        $mainId = (int)($_POST['product_id'] ?? 0);
        $pairedId = (int)($_POST['paired_product_id'] ?? 0);

        $addedMain = ($mainId > 0) ? addSingleProductToCart($pdo, $cartId, $mainId, 1, []) : false;
        $addedPaired = ($pairedId > 0 && $pairedId !== $mainId) ? addSingleProductToCart($pdo, $cartId, $pairedId, 1, []) : false;

        $bundleEval = revalidateCartPairingDiscounts($pdo, $cartId);

        if ($addedMain && $addedPaired) {
            if ($bundleEval['total_bundle_discount'] > 0) {
                setFlash('success', isJapanese()
                    ? 'ケーキとドリンクのペアリングセットをカートに追加しました！セット割引が自動適用されました。'
                    : 'Added both paired items to your cart! Bundle discount applied automatically.');
            } else {
                setFlash('success', isJapanese()
                    ? '2商品をカートに追加しました。'
                    : 'Added both items to your cart.');
            }
        } elseif ($addedMain || $addedPaired) {
            setFlash('warning', isJapanese()
                ? '一部の商品が在庫切れのため、在庫のある商品のみカートに追加しました。'
                : 'One item in the pairing was out of stock; only the available item was added.');
        } else {
            setFlash('warning', isJapanese()
                ? '選択された商品は現在在庫切れのため追加できません。'
                : 'These items are currently unavailable.');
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
        revalidateCartPairingDiscounts($pdo, $cartId);
        header("Location: cart.php");
        exit;
    }

    if ($action === 'remove') {
        $itemId = (int)($_POST['item_id'] ?? 0);
        $del = $pdo->prepare("DELETE FROM cart_items WHERE id = ? AND cart_id = ?");
        $del->execute([$itemId, $cartId]);
        // Automatically clears bundle discount if either paired product was removed
        revalidateCartPairingDiscounts($pdo, $cartId);
        setFlash('info', isJapanese() ? '商品をカートから削除しました。' : 'Item removed from your cart.');
        header("Location: cart.php");
        exit;
    }
}

// Compute all cart items & totals from the single shared checkout/pricing engine
$totals = calculateCartTotals($pdo, $cartId);
$items = $totals['items'];
$productSubtotal = $totals['eligible_product_subtotal'];
$individualSaleSavings = $totals['individual_sale_savings'];
$pairingDiscountTotal = $totals['pairing_discount_total'];
$appliedBundles = $totals['applied_bundles'];
$customizationTotal = $totals['customization_total'];
$effectiveProductSubtotal = $totals['effective_product_subtotal'];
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
            <h2><?= e(__('cart_empty', 'Your dessert cart is empty.')); ?></h2>
            <p style="color:var(--color-secondary-text); margin:12px 0 24px 0;">
                <?= isJapanese() ? '職人が丹精込めて作ったできたてスイーツをぜひご覧ください。' : 'Discover artisanal Japanese confections fresh from our Tokyo boutique.'; ?>
            </p>
            <a href="category.php" class="btn btn-primary btn-lg"><?= e(__('cart_empty_cta', 'Discover delicious treats now')); ?> &rarr;</a>
        </div>
    <?php else: ?>
        <?php if (!empty($appliedBundles)): ?>
            <div class="alert alert-success" style="margin-bottom:20px; flex-direction:column; align-items:flex-start; gap:4px;">
                <div>
                    <strong><?= isJapanese() ? 'ペアリングセット割引が適用中！' : 'Pairing Bundle Discount Active!'; ?></strong>
                    (-<?= formatPrice($pairingDiscountTotal); ?>)
                </div>
                <div style="font-size:0.84rem;">
                    <?php foreach ($appliedBundles as $ab): ?>
                        <div>
                            • <?= e(isJapanese() ? $ab['cake_name_ja'] : $ab['cake_name_en']); ?>
                            + <?= e(isJapanese() ? $ab['drink_name_ja'] : $ab['drink_name_en']); ?>
                            <?php if ((int)$ab['sets'] > 1): ?>&times; <?= (int)$ab['sets']; ?><?php endif; ?>
                            &mdash; <strong>-<?= formatPrice($ab['total_discount']); ?></strong>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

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
                            $isOnSale = !empty($item['is_on_sale']);
                            $unitDisc = (int)($item['discount_amount'] ?? 0);
                            $bundleDisc = (int)($item['bundle_discount_total'] ?? 0);
                            $bundleQty = (int)($item['bundle_matched_qty'] ?? 0);
                            $lineSubtotal = (int)$item['line_subtotal'];
                        ?>
                            <tr>
                                <td>
                                    <div class="cart-product-cell">
                                        <img src="../uploads/products/<?= e($item['image']); ?>" alt="<?= e(getLocalized($item, 'name')); ?>" class="cart-item-thumb" onerror="this.src='../assets/images/logo_banner.jpg'">
                                        <div>
                                            <div class="cart-item-title">
                                                <a href="product.php?id=<?= $item['product_id']; ?>"><?= e(getLocalized($item, 'name')); ?></a>
                                            </div>
                                            <?php if ($isOnSale): ?>
                                                <div style="margin-top:4px;">
                                                    <span class="badge badge-discount" style="font-size:0.7rem; padding:2px 7px;">
                                                        <?= e(__('special_offer_badge_short', 'SPECIAL OFFER')); ?> -<?= (int)$item['sale_discount_percent']; ?>%
                                                    </span>
                                                </div>
                                            <?php endif; ?>
                                            <?php if ($bundleDisc > 0): ?>
                                                <div style="margin-top:4px;">
                                                    <span class="badge" style="background:#FFE6EB; color:#C44569; font-size:0.72rem; padding:2px 8px; font-weight:700;">
                                                        <?= e(__('pairing_discount_applied', 'Bundle discount applied')); ?>
                                                        <?php if (!empty($item['bundle_partner_name_en'])): ?>
                                                            (<?= isJapanese() ? e($item['bundle_partner_name_ja']) . 'とセット' : 'with ' . e($item['bundle_partner_name_en']); ?>)
                                                        <?php endif; ?>
                                                    </span>
                                                </div>
                                            <?php elseif (!$isOnSale && $unitDisc > 0): ?>
                                                <div style="margin-top:4px;">
                                                    <span class="badge" style="background:#FFE6EB; color:#C44569; font-size:0.72rem; padding:2px 8px; font-weight:700;">
                                                        ✨ <?= e(__('special_offers_badge', 'Smart Offer')); ?> (-<?= (int)($item['discount_percent'] ?? 0); ?>% OFF)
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
                                    <?php if ($isOnSale): ?>
                                        <div style="font-size:0.8rem; text-decoration:line-through; color:var(--color-secondary-text);">
                                            <?= formatPrice($item['original_unit_price']); ?>
                                        </div>
                                        <div style="font-weight:700; color:#D6336C; font-size:1.05rem;">
                                            <?= formatPrice($item['selling_unit_price']); ?>
                                        </div>
                                    <?php else: ?>
                                        <div><?= formatPrice($item['selling_unit_price']); ?></div>
                                    <?php endif; ?>
                                    <?php if ($bundleDisc > 0): ?>
                                        <div style="font-size:0.75rem; color:#2E7D32; font-weight:600;">
                                            <?= isJapanese() ? 'セット割' : 'Bundle'; ?> -<?= formatPrice($bundleDisc); ?>
                                            <?php if ($bundleQty < (int)$item['quantity']): ?>
                                                (<?= $bundleQty; ?>/<?= (int)$item['quantity']; ?>)
                                            <?php endif; ?>
                                        </div>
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
                        <?= e(__('free_delivery_tip', 'Distance tiers: 0-3km: ¥300 | 3-5km: ¥500 | 5-10km: ¥800')); ?>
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

                <?php if ($individualSaleSavings > 0): ?>
                    <div class="summary-row" style="color:var(--color-btn-primary); font-size:0.84rem; font-weight:600;">
                        <span><?= isJapanese() ? '特別セール適用済みお得額' : 'Special Offer Savings Included'; ?>:</span>
                        <span>-<?= formatPrice($individualSaleSavings); ?></span>
                    </div>
                <?php endif; ?>

                <?php if ($pairingDiscountTotal > 0): ?>
                    <div class="summary-row" style="color:#2E7D32; font-weight:600;">
                        <span><?= e(__('pairing_cart_discount_label', 'Pairing Bundle Discount')); ?>:</span>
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
                            <span><strong><?= e(__('minigame_qualified_msg', 'Your order qualifies for the mini-game!')); ?></strong></span>
                        </div>
                        <div class="cart-mg-progress"><div class="cart-mg-progress-fill" style="width:100%;"></div></div>
                        <p class="cart-mg-desc"><?= e(__('cart_minigame_eligible_hint', 'Play Sweet Run during checkout for a chance to earn a ¥200 discount.')); ?></p>
                    </div>
                <?php else: ?>
                    <div class="cart-minigame-banner is-pending">
                        <div class="cart-mg-header">
                            <span><?= e(sprintf(__('cart_minigame_need_more_hint', 'Add %s more in products to unlock the Sweet Run Mini-Game for a ¥200 discount!'), formatPrice(MINIGAME_MIN_SUBTOTAL - $productSubtotal))); ?></span>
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
