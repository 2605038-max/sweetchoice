<?php
/**
 * Sweet Choice - Customer Favorites Page
 * View saved favorites, remove items, or quickly add them directly to the shopping cart.
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/auth.php';

$pdo = getDB();
$userId = $_SESSION['user_id'] ?? null;

// Handle manual query parameter toggle fallback
if (isset($_GET['toggle']) && is_numeric($_GET['toggle'])) {
    $toggleId = (int)$_GET['toggle'];
    if ($userId) {
        $chk = $pdo->prepare("SELECT id FROM favorites WHERE user_id = ? AND product_id = ?");
        $chk->execute([$userId, $toggleId]);
        if ($f = $chk->fetch()) {
            $del = $pdo->prepare("DELETE FROM favorites WHERE id = ?");
            $del->execute([$f['id']]);
        } else {
            $ins = $pdo->prepare("INSERT INTO favorites (user_id, product_id, created_at) VALUES (?, ?, NOW())");
            $ins->execute([$userId, $toggleId]);
        }
    } else {
        if (!isset($_SESSION['guest_favorites'])) $_SESSION['guest_favorites'] = [];
        $idx = array_search($toggleId, $_SESSION['guest_favorites']);
        if ($idx !== false) {
            unset($_SESSION['guest_favorites'][$idx]);
            $_SESSION['guest_favorites'] = array_values($_SESSION['guest_favorites']);
        } else {
            $_SESSION['guest_favorites'][] = $toggleId;
        }
    }
    header("Location: favorites.php");
    exit;
}

// Fetch favorite products
$favoriteProducts = [];

if ($userId) {
    $stmt = $pdo->prepare("SELECT p.*, c.name_en AS category_name_en, c.name_ja AS category_name_ja 
                           FROM favorites f 
                           JOIN products p ON f.product_id = p.id 
                           JOIN categories c ON p.category_id = c.id 
                           WHERE f.user_id = ? 
                           ORDER BY f.created_at DESC");
    $stmt->execute([$userId]);
    $favoriteProducts = $stmt->fetchAll();
} else {
    $favIds = $_SESSION['guest_favorites'] ?? [];
    if (!empty($favIds)) {
        $placeholders = implode(',', array_fill(0, count($favIds), '?'));
        $stmt = $pdo->prepare("SELECT p.*, c.name_en AS category_name_en, c.name_ja AS category_name_ja 
                               FROM products p 
                               JOIN categories c ON p.category_id = c.id 
                               WHERE p.id IN ($placeholders)");
        $stmt->execute($favIds);
        $favoriteProducts = $stmt->fetchAll();
    }
}

$pageTitle = __('favorites_title', 'My Favorites');
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container" style="padding: 40px 20px;">
    <div class="section-header" style="text-align:left; margin-bottom:24px;">
        <span class="section-tag"><?= e(__('nav_favorites', 'Favorites')); ?></span>
        <h1 class="section-title"><?= e(__('favorites_title', 'My Favorite Desserts')); ?></h1>
        <p class="section-subtitle" style="margin:0;">
            <?= isJapanese() ? 'お気に入りに保存したスイーツをいつでも簡単にご注文いただけます。' : 'Your curated collection of dream desserts, ready for easy reordering.'; ?>
        </p>
    </div>

    <?php if (empty($favoriteProducts)): ?>
        <div style="background:#FFFFFF; border:1px solid var(--color-border); border-radius:var(--radius-md); padding:50px 20px; text-align:center; box-shadow:var(--shadow-sm);">
            <h3><?= e(__('no_favorites', 'You have no saved favorites yet.')); ?></h3>
            <p style="color:var(--color-secondary-text); margin:8px 0 20px 0;">Browse our artisanal cakes, purin puddings, and treats and tap the heart icon!</p>
            <a href="category.php" class="btn btn-primary"><?= e(__('cart_empty_cta', 'Explore Desserts')); ?></a>
        </div>
    <?php else: ?>
        <div class="product-grid">
            <?php foreach ($favoriteProducts as $prod): 
                $isSoldOut = ($prod['availability'] === 'sold_out' || (int)$prod['stock'] <= 0);
                $prodPricing = getProductPricing($prod);
            ?>
                <div class="product-card">
                    <div class="product-img-wrapper">
                        <div class="product-badges">
                            <?php if ($prodPricing['is_on_sale']): ?>
                                <span class="badge badge-discount">-<?= $prodPricing['sale_discount_percent']; ?>% OFF</span>
                            <?php endif; ?>
                            <?= renderAvailabilityBadge($prod['availability']); ?>
                        </div>
                        <a href="favorites.php?toggle=<?= $prod['id']; ?>" class="btn-favorite active" title="Remove from favorites" aria-label="Remove from favorites">
                            <svg class="heart-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/></svg>
                        </a>
                        <a href="product.php?id=<?= $prod['id']; ?>">
                            <img src="../uploads/products/<?= e($prod['image']); ?>" alt="<?= e(getLocalized($prod, 'name')); ?>" onerror="this.src='../assets/images/logo_banner.jpg'">
                        </a>
                    </div>

                    <div class="product-body">
                        <div>
                            <div class="product-category-tag"><?= e(getLocalized($prod, 'category_name')); ?></div>
                            <h3 class="product-title">
                                <a href="product.php?id=<?= $prod['id']; ?>"><?= e(getLocalized($prod, 'name')); ?></a>
                            </h3>
                            <p class="product-desc"><?= e(getLocalized($prod, 'description')); ?></p>
                        </div>

                        <div class="product-footer">
                            <div class="price-container">
                                <?php if ($prodPricing['is_on_sale']): ?>
                                    <span class="price-original"><?= formatPrice($prodPricing['original_price']); ?></span>
                                    <span class="product-price price-discounted"><?= formatPrice($prodPricing['current_price']); ?></span>
                                <?php else: ?>
                                    <span class="product-price"><?= formatPrice($prodPricing['current_price']); ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="product-card-actions">
                                <a href="product.php?id=<?= $prod['id']; ?>" class="product-card-btn product-card-btn-details"><?= e(__('view_details', 'Details')); ?></a>
                                <?php if ($isSoldOut): ?>
                                    <span class="badge badge-sold-out product-card-soldout"><?= e(__('out_of_stock', 'Sold Out')); ?></span>
                                <?php else: ?>
                                    <form action="cart.php" method="POST" class="product-card-cart-form">
                                        <input type="hidden" name="action" value="add">
                                        <input type="hidden" name="product_id" value="<?= $prod['id']; ?>">
                                        <input type="hidden" name="quantity" value="1">
                                        <button type="submit" class="product-card-btn product-card-btn-cart"><?= e(__('add_to_cart', 'Add to Cart')); ?></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
