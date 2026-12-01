<?php
/**
 * Sweet Choice - Professional Japanese Artisan Patisserie Storefront
 * Handcrafted Japanese Desserts & Confections E-Commerce Platform
 */

$pageTitle = 'Home';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/pairings.php';

// 1. Fetch active hero banners from MySQL
$bannerStmt = $pdo->query("SELECT * FROM banners WHERE is_active = 1 ORDER BY sort_order ASC, id ASC");
$banners = $bannerStmt->fetchAll(PDO::FETCH_ASSOC);

// 2. Fetch categories from MySQL (All active categories)
$catStmt = $pdo->query("
    SELECT c.*, 
           (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id AND p.availability != 'sold_out') AS active_count
    FROM categories c 
    WHERE c.is_active = 1 
    ORDER BY c.sort_order ASC, c.id ASC
");
$categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);

// 3. Special Offers: Active Individual Product Sales from the single shared `products` pricing source
$specialOffers = getActiveSpecialOffers($pdo, 4);

// 4. Curated Cake & Drink Pairings: Signature in-stock Cake + Drink bundle sets
$showcasePairingSets = getShowcasePairingSets($pdo, 3);

// 5. Seasonal & Limited Edition Campaign (Items from category 6 or limited availability)
$seasonStmt = $pdo->query("
    SELECT p.*, c.name_en AS category_name_en, c.name_ja AS category_name_ja, c.slug AS category_slug
    FROM products p 
    JOIN categories c ON p.category_id = c.id 
    WHERE (c.slug = 'seasonal' OR p.availability = 'limited') AND p.availability != 'sold_out'
    ORDER BY p.is_popular DESC, p.id ASC 
    LIMIT 3
");
$seasonalProducts = $seasonStmt->fetchAll(PDO::FETCH_ASSOC);

// 6. Hybrid Popular Products Selection Logic (Target: 8 items to match grid row layout, zero duplicates)
$targetPopularCount = 8;
$popularProducts = [];
$selectedPopularIds = [];

// Priority 1 (Manually Featured): Feature in Popular Items Section flag is enabled (true / 1), Available, Stock > 0
$p1Stmt = $pdo->prepare("
    SELECT p.*, c.name_en AS category_name_en, c.name_ja AS category_name_ja, c.slug AS category_slug
    FROM products p
    JOIN categories c ON p.category_id = c.id
    WHERE p.is_popular = 1 
      AND p.availability = 'available' 
      AND p.stock > 0
    ORDER BY p.id ASC
    LIMIT ?
");
$p1Stmt->bindValue(1, $targetPopularCount, PDO::PARAM_INT);
$p1Stmt->execute();
$p1Items = $p1Stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($p1Items as $item) {
    $popularProducts[] = $item;
    $selectedPopularIds[] = (int)$item['id'];
}

// Priority 2 (Top-Selling Fallback): If fewer items than target count are featured, fill using top-selling desserts from completed orders
$remainingSlots = $targetPopularCount - count($popularProducts);
if ($remainingSlots > 0) {
    $placeholders = !empty($selectedPopularIds) ? implode(',', array_fill(0, count($selectedPopularIds), '?')) : '0';
    $p2Sql = "
        SELECT p.*, c.name_en AS category_name_en, c.name_ja AS category_name_ja, c.slug AS category_slug,
               COALESCE(SUM(oi.quantity), 0) AS total_sold
        FROM products p
        JOIN categories c ON p.category_id = c.id
        JOIN order_items oi ON oi.product_id = p.id
        JOIN orders o ON oi.order_id = o.id
        WHERE o.status IN ('Completed', 'Delivered')
          AND p.availability = 'available'
          AND p.stock > 0
          AND p.id NOT IN ($placeholders)
        GROUP BY p.id
        ORDER BY total_sold DESC, p.id ASC
        LIMIT ?
    ";
    $p2Stmt = $pdo->prepare($p2Sql);
    $paramIdx = 1;
    foreach ($selectedPopularIds as $id) {
        $p2Stmt->bindValue($paramIdx++, $id, PDO::PARAM_INT);
    }
    $p2Stmt->bindValue($paramIdx, $remainingSlots, PDO::PARAM_INT);
    $p2Stmt->execute();
    $p2Items = $p2Stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($p2Items as $item) {
        $popularProducts[] = $item;
        $selectedPopularIds[] = (int)$item['id'];
    }
}

// Priority 3 (Fallback if no orders exist yet): Fill remaining slots with newest available desserts in stock
$remainingSlots = $targetPopularCount - count($popularProducts);
if ($remainingSlots > 0) {
    $placeholders = !empty($selectedPopularIds) ? implode(',', array_fill(0, count($selectedPopularIds), '?')) : '0';
    $p3Sql = "
        SELECT p.*, c.name_en AS category_name_en, c.name_ja AS category_name_ja, c.slug AS category_slug
        FROM products p
        JOIN categories c ON p.category_id = c.id
        WHERE p.availability = 'available'
          AND p.stock > 0
          AND p.id NOT IN ($placeholders)
        ORDER BY p.id DESC
        LIMIT ?
    ";
    $p3Stmt = $pdo->prepare($p3Sql);
    $paramIdx = 1;
    foreach ($selectedPopularIds as $id) {
        $p3Stmt->bindValue($paramIdx++, $id, PDO::PARAM_INT);
    }
    $p3Stmt->bindValue($paramIdx, $remainingSlots, PDO::PARAM_INT);
    $p3Stmt->execute();
    $p3Items = $p3Stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($p3Items as $item) {
        $popularProducts[] = $item;
        $selectedPopularIds[] = (int)$item['id'];
    }
}
?>

<!-- 1. Hero Section -->
<section class="hero-slider-section">
    <div class="slider-container">
        <div class="slides-wrapper">
            <?php foreach ($banners as $index => $banner): ?>
                <div class="hero-slide">
                    <img src="../uploads/banners/<?= e($banner['image']); ?>" alt="<?= e(getLocalized($banner, 'title')); ?>" class="slide-bg-img" onerror="this.src='../assets/images/logo_banner.jpg'">
                    <div class="slide-overlay"></div>
                    <div class="slide-content">
                        <span class="slide-atelier-badge">ATELIER GINZA TOKYO</span>
                        <h1 class="slide-title"><?= e(getLocalized($banner, 'title') ?: __('hero_title', isJapanese() ? '心ほどける、特別な甘いひとときを。' : 'Discover Your Perfect Sweet Moment.')); ?></h1>
                        <p class="slide-subtitle"><?= e(getLocalized($banner, 'subtitle') ?: __('hero_subtitle', isJapanese() ? '選び抜かれた素材と職人の手仕事で、日常に寄り添う至福のスイーツをお届けします。' : 'Handcrafted desserts, thoughtfully selected to make every moment special.')); ?></p>
                        
                        <div class="hero-cta-group">
                            <a href="category.php" class="btn btn-primary btn-lg">
                                <?= e(__('hero_cta_explore', isJapanese() ? 'コレクションを見る' : 'Explore Our Collection')); ?>
                            </a>
                            <a href="#ai-recommendation-section" class="btn btn-secondary btn-lg">
                                <?= e(__('hero_cta_sommelier', isJapanese() ? 'おすすめデザートを見つける' : 'Find Your Perfect Dessert')); ?>
                            </a>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if (count($banners) > 1): ?>
            <div class="slider-controls">
                <button type="button" class="slider-arrow slider-prev" aria-label="Previous Slide">&larr;</button>
                <div class="slider-dots"></div>
                <button type="button" class="slider-arrow slider-next" aria-label="Next Slide">&rarr;</button>
            </div>
        <?php endif; ?>
    </div>
</section>

<!-- 2. Hybrid Popular Products Section (Directly Under Banners) -->
<?php if (!empty($popularProducts)): ?>
<section class="popular-products-section">
    <div class="container">
        <div class="section-header">
            <span class="section-tag section-tag-natural"><?= e(__('popular_tag', isJapanese() ? '厳選人気商品' : 'Boutique Favorites')); ?></span>
            <h2 class="section-title"><?= e(__('popular_title', 'Popular Items')); ?></h2>
            <p class="section-subtitle"><?= e(__('popular_subtitle', 'Customer favorites baked fresh with passion and precision')); ?></p>
        </div>

        <div class="product-grid">
            <?php foreach ($popularProducts as $popItem): 
                $isFav = isProductFavorited($pdo, (int)$popItem['id']);
                $popPricing = getProductPricing($popItem);
            ?>
                <div class="product-card">
                    <div class="product-img-wrapper">
                        <div class="product-badges">
                            <?php if ($popPricing['is_on_sale']): ?>
                                <span class="badge badge-discount">-<?= $popPricing['sale_discount_percent']; ?>% OFF</span>
                            <?php endif; ?>
                            <?= renderAvailabilityBadge($popItem['availability']); ?>
                            <?php if (!empty($popItem['is_popular'])): ?>
                                <span class="badge badge-popular"><?= e(__('badge_popular', isJapanese() ? '人気' : 'Popular')); ?></span>
                            <?php endif; ?>
                        </div>
                        <button type="button" class="btn-favorite <?= $isFav ? 'active' : ''; ?>" data-product-id="<?= $popItem['id']; ?>" title="<?= e(__('add_to_favorites', 'Favorite')); ?>" aria-label="<?= e(__('add_to_favorites', 'Favorite')); ?>">
                            <svg class="heart-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/></svg>
                        </button>
                        <a href="product.php?id=<?= $popItem['id']; ?>" class="product-img-link">
                            <img src="../uploads/products/<?= e($popItem['image']); ?>" alt="<?= e(getLocalized($popItem, 'name')); ?>" onerror="this.src='../assets/images/logo_banner.jpg'">
                        </a>
                    </div>

                    <div class="product-body">
                        <div>
                            <div class="product-category-tag"><?= e(getLocalized($popItem, 'category_name')); ?></div>
                            <h3 class="product-title">
                                <a href="product.php?id=<?= $popItem['id']; ?>"><?= e(getLocalized($popItem, 'name')); ?></a>
                            </h3>
                            <p class="product-desc"><?= e(getLocalized($popItem, 'description')); ?></p>
                        </div>

                        <div class="product-stock-indicator">
                            <span class="stock-dot"></span>
                            <span class="stock-text"><?= (int)$popItem['stock']; ?> <?= e(__('units_available', 'units in stock')); ?></span>
                        </div>

                        <div class="product-footer">
                            <div class="price-container">
                                <?php if ($popPricing['is_on_sale']): ?>
                                    <span class="price-original"><?= formatPrice($popPricing['original_price']); ?></span>
                                    <span class="product-price price-discounted"><?= formatPrice($popPricing['current_price']); ?></span>
                                <?php else: ?>
                                    <span class="product-price"><?= formatPrice($popPricing['current_price']); ?></span>
                                <?php endif; ?>
                            </div>

                            <div class="product-card-actions">
                                <a href="product.php?id=<?= $popItem['id']; ?>" class="product-card-btn product-card-btn-details">
                                    <?= e(__('view_details', 'Details')); ?>
                                </a>
                                <form action="cart.php" method="POST" class="add-to-cart-form product-card-cart-form">
                                    <input type="hidden" name="action" value="add">
                                    <input type="hidden" name="product_id" value="<?= $popItem['id']; ?>">
                                    <input type="hidden" name="quantity" value="1">
                                    <button type="submit" class="product-card-btn product-card-btn-cart">
                                        <?= e(__('add_to_cart', 'Add to Cart')); ?>
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- Brand Values Bar -->
<div class="brand-values-strip">
    <div class="container values-container">
        <div class="value-item">
            <span class="value-accent">01</span>
            <div>
                <strong><?= isJapanese() ? '北海道産 純生クリーム' : '100% Hokkaido Pure Dairy'; ?></strong>
                <p><?= isJapanese() ? '雑味のない繊細で軽やかな口どけ' : 'Ethereal, cloud-soft milk textures'; ?></p>
            </div>
        </div>
        <div class="value-divider"></div>
        <div class="value-item">
            <span class="value-accent">02</span>
            <div>
                <strong><?= isJapanese() ? '京都宇治 石臼挽き抹茶' : 'Kyoto Ceremonial Matcha'; ?></strong>
                <p><?= isJapanese() ? '伝統の石臼で丹念に挽かれた芳醇な香り' : 'Single-origin traditional stone ground'; ?></p>
            </div>
        </div>
        <div class="value-divider"></div>
        <div class="value-item">
            <span class="value-accent">03</span>
            <div>
                <strong><?= isJapanese() ? '毎朝アトリエで手作り' : 'Daily Fresh Boutique Baking'; ?></strong>
                <p><?= isJapanese() ? '注文に合わせて最高の状態でお届け' : 'Small artisanal batches daily'; ?></p>
            </div>
        </div>
        <div class="value-divider"></div>
        <div class="value-item">
            <span class="value-accent">04</span>
            <div>
                <strong><?= isJapanese() ? '銀座本店受取＆指定配達' : 'Ginza Pickup & Local Delivery'; ?></strong>
                <p><?= isJapanese() ? '時間帯指定・丁寧な温度管理配送' : 'Precise temperature-controlled service'; ?></p>
            </div>
        </div>
    </div>
</div>

<!-- 2. Smart Special Offers (High Priority Business Concept) -->
<?php if (!empty($specialOffers)): ?>
<section class="smart-offers-section">
    <div class="container">
        <div class="section-header">
            <span class="section-tag section-tag-natural"><?= e(__('special_offers_tag', 'Smart Special Offers')); ?></span>
            <h2 class="section-title"><?= e(__('special_offers_title', 'Freshly Baked with Dynamic Savings')); ?></h2>
            <p class="section-subtitle"><?= e(__('special_offers_subtitle', 'Enjoy special inventory-based savings on our handcrafted favorites while daily allocations last.')); ?></p>
        </div>

        <div class="product-grid">
            <?php foreach ($specialOffers as $spItem): 
                $spPricing = $spItem['pricing'] ?? getProductPricing($spItem);
                $isFav = isProductFavorited($pdo, (int)$spItem['id']);
            ?>
                <div class="product-card smart-offer-card">
                    <div class="product-img-wrapper">
                        <div class="product-badges">
                            <?php if ($spPricing['is_on_sale']): ?>
                                <span class="badge badge-discount">-<?= $spPricing['sale_discount_percent']; ?>% OFF</span>
                                <span class="badge badge-promo"><?= e(__('special_offer_badge_short', 'SPECIAL OFFER')); ?></span>
                            <?php else: ?>
                                <?= renderAvailabilityBadge($spItem['availability']); ?>
                            <?php endif; ?>
                        </div>
                        <button type="button" class="btn-favorite <?= $isFav ? 'active' : ''; ?>" data-product-id="<?= $spItem['id']; ?>" title="<?= e(__('add_to_favorites', 'Favorite')); ?>" aria-label="<?= e(__('add_to_favorites', 'Favorite')); ?>">
                            <svg class="heart-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/></svg>
                        </button>
                        <a href="product.php?id=<?= $spItem['id']; ?>" class="product-img-link">
                            <img src="../uploads/products/<?= e($spItem['image']); ?>" alt="<?= e(getLocalized($spItem, 'name')); ?>" onerror="this.src='../assets/images/logo_banner.jpg'">
                        </a>
                    </div>

                    <div class="product-body">
                        <div>
                            <div class="product-category-tag"><?= e(getLocalized($spItem, 'category_name')); ?></div>
                            <h3 class="product-title">
                                <a href="product.php?id=<?= $spItem['id']; ?>"><?= e(getLocalized($spItem, 'name')); ?></a>
                            </h3>
                            <p class="product-desc"><?= e(getLocalized($spItem, 'description')); ?></p>
                        </div>

                        <div class="product-stock-indicator">
                            <span class="stock-dot"></span>
                            <span class="stock-text"><?= (int)$spItem['stock']; ?> <?= e(__('units_available', 'units in stock')); ?></span>
                        </div>

                        <div class="product-footer">
                            <div class="price-container">
                                <?php if ($spPricing['is_on_sale']): ?>
                                    <span class="price-original"><?= formatPrice($spPricing['original_price']); ?></span>
                                    <span class="product-price price-discounted"><?= formatPrice($spPricing['current_price']); ?></span>
                                <?php else: ?>
                                    <span class="product-price"><?= formatPrice($spPricing['current_price']); ?></span>
                                <?php endif; ?>
                            </div>

                            <div class="product-card-actions">
                                <a href="product.php?id=<?= $spItem['id']; ?>" class="product-card-btn product-card-btn-details">
                                    <?= e(__('view_details', 'Details')); ?>
                                </a>
                                <form action="cart.php" method="POST" class="add-to-cart-form product-card-cart-form">
                                    <input type="hidden" name="action" value="add">
                                    <input type="hidden" name="product_id" value="<?= $spItem['id']; ?>">
                                    <input type="hidden" name="quantity" value="1">
                                    <?php if (!empty($spPricing['is_on_sale'])): ?>
                                        <input type="hidden" name="is_special_offer" value="1">
                                    <?php endif; ?>
                                    <button type="submit" class="product-card-btn product-card-btn-cart">
                                        <?= e(__('add_to_cart', 'Add to Cart')); ?>
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- 3. Explore Our Collections -->
<section class="collections-section">
    <div class="container">
        <div class="section-header">
            <span class="section-tag"><?= e(__('collections_tag', 'Curated Collections')); ?></span>
            <h2 class="section-title"><?= e(__('collections_title', 'Explore Our Collections')); ?></h2>
            <p class="section-subtitle"><?= e(__('collections_subtitle', 'From airy sponge cakes to delicate Parisian macarons, each piece is handcrafted daily.')); ?></p>
        </div>

        <div class="collections-grid">
            <?php foreach ($categories as $cat): 
                $fallbackImg = 'cat_' . ($cat['slug'] ?? 'cakes') . '.jpg';
                $catImg = !empty($cat['image']) ? $cat['image'] : $fallbackImg;
            ?>
                <a href="category.php?category=<?= $cat['id']; ?>" class="collection-card">
                    <div class="collection-img-wrap">
                        <img src="../uploads/products/<?= e($catImg); ?>" alt="<?= e(getLocalized($cat, 'name')); ?>" onerror="this.src='../assets/images/logo_banner.jpg'">
                        <div class="collection-overlay"></div>
                    </div>
                    <div class="collection-info">
                        <span class="collection-count"><?= (int)($cat['active_count'] ?? 0); ?> <?= isJapanese() ? '品目' : 'Selections'; ?></span>
                        <h3 class="collection-name"><?= e(getLocalized($cat, 'name')); ?></h3>
                        <p class="collection-desc"><?= e(getLocalized($cat, 'description')); ?></p>
                        <span class="collection-link-text"><?= isJapanese() ? 'メニューを見る &rarr;' : 'Explore Collection &rarr;'; ?></span>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- 4. Smart Dessert Recommendations -->
<?php
require_once __DIR__ . '/../includes/tags.php';

$dynamicFeelingTags = getActiveHomepageTags($pdo, 'feeling');
$dynamicFlavorTags = getActiveHomepageTags($pdo, 'flavor');

// Safe fallback so the homepage never renders blank if a category has no active tags
if (empty($dynamicFeelingTags)) {
    $fallbackFeelings = [
        'happy' => __('mood_happy', 'Happy'),
        'sad' => __('mood_sad', 'Sad'),
        'stressed' => __('mood_stressed', 'Stressed'),
        'tired' => __('mood_tired', 'Tired'),
        'romantic' => __('mood_romantic', 'Romantic'),
        'celebrating' => __('mood_celebrating', 'Celebrating'),
        'relaxed' => __('mood_relaxed', 'Relaxed'),
        'energetic' => __('mood_energetic', 'Energetic'),
    ];
    foreach ($fallbackFeelings as $slug => $label) {
        $dynamicFeelingTags[] = ['slug' => $slug, 'name_en' => $label, 'name_ja' => $label];
    }
}
if (empty($dynamicFlavorTags)) {
    $fallbackFlavors = [
        'cake' => __('taste_cake', 'Cake'),
        'chocolate' => __('taste_chocolate', 'Chocolate'),
        'fruit' => __('taste_fruit', 'Fruit'),
        'creamy' => __('taste_creamy', 'Creamy'),
        'cookie' => __('taste_cookie', 'Cookie'),
        'pudding' => __('taste_pudding', 'Pudding'),
        'very_sweet' => __('taste_very_sweet', 'Very Sweet'),
        'light_sweetness' => __('taste_light_sweetness', 'Light Sweetness'),
    ];
    foreach ($fallbackFlavors as $slug => $label) {
        $dynamicFlavorTags[] = ['slug' => $slug, 'name_en' => $label, 'name_ja' => $label];
    }
}
?>
<section class="ai-recommendation-section" id="ai-recommendation-section"
    data-lang-view-details="<?= e(__('view_details', 'Details')); ?>"
    data-lang-add-to-cart="<?= e(__('add_to_cart', 'Add to Cart')); ?>"
    data-lang-sold-out="<?= e(__('out_of_stock', 'Sold Out')); ?>"
    data-lang-loading="<?= e(__('ai_loading', 'Analyzing flavor profiles & pairing desserts...')); ?>"
    data-lang-choose-again="<?= isJapanese() ? 'もう一度選ぶ' : 'Choose Again'; ?>"
    data-lang-best-match="<?= isJapanese() ? '★ ベストマッチ' : '★ Best Match'; ?>"
    data-lang-close-match="<?= isJapanese() ? '✦ 近いおすすめ' : '✦ Close Match'; ?>"
    data-lang-show-all="<?= isJapanese() ? 'すべてのおすすめを見る' : 'Show All Recommendations'; ?>"
    data-lang-close-match-notice="<?= isJapanese() ? '両方の条件に完全一致する商品が現在ないため、どちらかの条件に合う近いおすすめをご提案しています。' : 'No dessert matched both tags exactly, so here are our closest matches based on your selection.'; ?>"
    data-lang-no-match="<?= isJapanese() ? '条件に一致するデザートが見つかりませんでした。別の気分や味を選んでみてください！' : 'No desserts found matching this pairing. Try another mood or flavor!'; ?>">
    
    <div class="container ai-section-container">
        <div class="section-header">
            <span class="section-tag section-tag-natural"><?= e(__('ai_section_badge', 'Personalized Dessert Finder')); ?></span>
            <h2 class="section-title"><?= e(__('ai_title', 'What are you craving today?')); ?></h2>
            <p class="section-subtitle"><?= e(__('ai_subtitle', 'Select your current mood and favorite flavor note to get an instant tailored recommendation.')); ?></p>
        </div>

        <!-- Step 1: Selection Form Card -->
        <div class="ai-recommendation-card ai-selection-card" id="ai-selection-card">
            <!-- Mood Picker -->
            <div class="ai-filter-group">
                <label class="ai-label">
                    <span class="label-badge">Step 1</span>
                    <?= e(__('ai_mood_label', 'How are you feeling?')); ?>
                </label>
                <div class="ai-pill-grid">
                    <?php
                    $firstMood = true;
                    foreach ($dynamicFeelingTags as $feelingTag): ?>
                        <button type="button" class="ai-pill ai-mood-pill <?= $firstMood ? 'active' : ''; ?>" data-mood="<?= e($feelingTag['slug']); ?>">
                            <?= e(getLocalizedTagName($feelingTag)); ?>
                        </button>
                    <?php $firstMood = false; endforeach; ?>
                </div>
            </div>

            <!-- Taste Picker -->
            <div class="ai-filter-group">
                <label class="ai-label">
                    <span class="label-badge">Step 2</span>
                    <?= e(__('ai_taste_label', 'What flavor profile are you craving?')); ?>
                </label>
                <div class="ai-pill-grid">
                    <?php
                    $firstTaste = true;
                    foreach ($dynamicFlavorTags as $flavorTag): ?>
                        <button type="button" class="ai-pill ai-taste-pill <?= $firstTaste ? 'active' : ''; ?>" data-taste="<?= e($flavorTag['slug']); ?>">
                            <?= e(getLocalizedTagName($flavorTag)); ?>
                        </button>
                    <?php $firstTaste = false; endforeach; ?>
                </div>
            </div>

            <div class="ai-form-actions">
                <button type="button" id="ai-find-btn" class="btn btn-primary ai-submit-btn">
                    <?= e(__('ai_button_find', 'Find My Perfect Dessert')); ?>
                </button>
            </div>
        </div>

        <!-- Step 2: Recommendation Result Card (Initially Hidden Below the Form) -->
        <div id="ai-result-section" class="ai-recommendation-card ai-result-card-wrapper" style="display: none;">
            <div class="ai-result-header">
                <div>
                    <span class="ai-result-badge"><?= isJapanese() ? 'シェフの厳選ペアリング' : 'Chef Curated Pairing'; ?></span>
                    <h3 class="ai-result-heading"><?= e(__('ai_result_title', 'Your Dessert Matches')); ?></h3>
                </div>
                <button type="button" id="ai-choose-again-btn" class="btn btn-secondary btn-sm ai-choose-again-btn">
                    <?= isJapanese() ? '↺ もう一度選ぶ' : '↺ Choose Again'; ?>
                </button>
            </div>

            <div id="ai-result-container" class="ai-result-area">
                <!-- Dynamically populated by recommendation.js -->
            </div>
        </div>
    </div>
</section>

<!-- 5. Inventory-Based Product Pairing Section -->
<?php if (!empty($showcasePairingSets)): ?>
<section class="pairings-showcase-section">
    <div class="container">
        <div class="section-header">
            <span class="section-tag section-tag-natural"><?= e(__('pairings_tag', "Chef's Harmony")); ?></span>
            <h2 class="section-title"><?= e(__('pairings_title', 'Complementary Pairings')); ?></h2>
            <p class="section-subtitle"><?= e(__('pairings_subtitle', 'Elevate your tasting experience with curated combinations of desserts and beverages, complete with bundle savings.')); ?></p>
        </div>

        <div class="pairings-grid">
            <?php foreach ($showcasePairingSets as $set): 
                $d = $set['dessert'];
                $b = $set['drink'];
                $dPricing = $d['pricing'] ?? getProductPricing($d);
                $bPricing = $b['pricing'] ?? getProductPricing($b);
                $pairNote = isJapanese() ? ($set['pairing_note_ja'] ?? '') : ($set['pairing_note_en'] ?? '');
            ?>
                <div class="pairing-combo-card">
                    <div class="pairing-header">
                        <span class="pairing-badge"><?= e(__('pairings_combo_label', 'Pairing Set')); ?></span>
                        <?php if ($set['savings'] > 0): ?>
                            <span class="pairing-savings-badge"><?= sprintf(e(__('pairings_save_badge', 'Save %s')), formatPrice($set['savings'])); ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="pairing-items-row">
                        <!-- Dessert / Cake -->
                        <div class="pairing-single-item">
                            <div class="pairing-item-thumb">
                                <img src="../uploads/products/<?= e($d['image']); ?>" alt="<?= e(getLocalized($d, 'name')); ?>" onerror="this.src='../assets/images/logo_banner.jpg'">
                            </div>
                            <div class="pairing-item-meta">
                                <span class="pairing-item-role"><?= isJapanese() ? 'ケーキ' : 'Cake'; ?></span>
                                <strong class="pairing-item-name"><a href="product.php?id=<?= $d['id']; ?>"><?= e(getLocalized($d, 'name')); ?></a></strong>
                                <div>
                                    <?php if ($dPricing['is_on_sale']): ?>
                                        <span class="price-original" style="font-size:0.78rem;"><?= formatPrice($dPricing['original_price']); ?></span>
                                        <span class="pairing-item-price" style="color:var(--color-btn-primary);"><?= formatPrice($dPricing['current_price']); ?></span>
                                    <?php else: ?>
                                        <span class="pairing-item-price"><?= formatPrice($dPricing['current_price']); ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Plus Sign -->
                        <div class="pairing-plus-sign">+</div>

                        <!-- Beverage -->
                        <div class="pairing-single-item">
                            <div class="pairing-item-thumb">
                                <img src="../uploads/products/<?= e($b['image']); ?>" alt="<?= e(getLocalized($b, 'name')); ?>" onerror="this.src='../assets/images/logo_banner.jpg'">
                            </div>
                            <div class="pairing-item-meta">
                                <span class="pairing-item-role"><?= isJapanese() ? 'ドリンク' : 'Drink'; ?></span>
                                <strong class="pairing-item-name"><a href="product.php?id=<?= $b['id']; ?>"><?= e(getLocalized($b, 'name')); ?></a></strong>
                                <div>
                                    <?php if ($bPricing['is_on_sale']): ?>
                                        <span class="price-original" style="font-size:0.78rem;"><?= formatPrice($bPricing['original_price']); ?></span>
                                        <span class="pairing-item-price" style="color:var(--color-btn-primary);"><?= formatPrice($bPricing['current_price']); ?></span>
                                    <?php else: ?>
                                        <span class="pairing-item-price"><?= formatPrice($bPricing['current_price']); ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php if (!empty($pairNote)): ?>
                        <p style="font-size:0.8rem; color:var(--color-text-secondary); margin:0 0 12px 0; text-align:center; line-height:1.45;">
                            <?= e($pairNote); ?>
                        </p>
                    <?php endif; ?>

                    <!-- Pricing & Quick Action -->
                    <div class="pairing-footer" style="flex-direction:column; align-items:stretch; gap:12px;">
                        <div style="display:flex; align-items:center; justify-content:space-between;">
                            <span class="pairing-total-label"><?= e(__('pairings_combo_price', 'Bundle Price')); ?></span>
                            <div class="pairing-total-price">
                                <?php if ($set['savings'] > 0): ?>
                                    <span class="price-original" style="font-size:0.9rem;"><?= formatPrice($set['regular_total']); ?></span>
                                <?php endif; ?>
                                <strong><?= formatPrice($set['combo_total']); ?></strong>
                            </div>
                        </div>

                        <div class="pairing-actions" style="display:flex; gap:8px; align-items:center;">
                            <a href="product.php?id=<?= $d['id']; ?>" class="btn btn-secondary btn-sm" style="white-space:nowrap;">
                                <?= e(__('view_details', 'Details')); ?>
                            </a>
                            <form action="cart.php" method="POST" style="margin:0; flex:1; display:flex;">
                                <input type="hidden" name="action" value="add_bundle">
                                <input type="hidden" name="product_id" value="<?= $d['id']; ?>">
                                <input type="hidden" name="paired_product_id" value="<?= $b['id']; ?>">
                                <button type="submit" class="btn btn-primary btn-sm btn-block" style="white-space:nowrap;">
                                    <?= e(__('pairing_add_bundle', '+ Add Both (Bundle)')); ?>
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- 6. Seasonal & Limited Edition Campaign -->
<?php if (!empty($seasonalProducts)): ?>
<section class="seasonal-campaign-section">
    <div class="container">
        <div class="section-header">
            <span class="section-tag"><?= e(__('seasonal_campaign_tag', 'Seasonal Edition')); ?></span>
            <h2 class="section-title"><?= e(__('seasonal_campaign_title', 'Artisanal Seasonal Campaign')); ?></h2>
            <p class="section-subtitle"><?= e(__('seasonal_campaign_subtitle', 'Limited-edition confections celebrating the fleeting beauty of seasonal ingredients.')); ?></p>
        </div>

        <div class="product-grid seasonal-grid">
            <?php foreach ($seasonalProducts as $seasonProd): 
                $isFav = isProductFavorited($pdo, (int)$seasonProd['id']);
                $seasonPricing = getProductPricing($seasonProd);
            ?>
                <div class="product-card seasonal-card">
                    <div class="product-img-wrapper">
                        <div class="product-badges">
                            <?php if ($seasonPricing['is_on_sale']): ?>
                                <span class="badge badge-discount">-<?= $seasonPricing['sale_discount_percent']; ?>% OFF</span>
                            <?php endif; ?>
                            <span class="badge badge-limited"><?= e(__('limited_stock', 'Limited Edition')); ?></span>
                        </div>
                        <button type="button" class="btn-favorite <?= $isFav ? 'active' : ''; ?>" data-product-id="<?= $seasonProd['id']; ?>" title="<?= e(__('add_to_favorites', 'Favorite')); ?>" aria-label="<?= e(__('add_to_favorites', 'Favorite')); ?>">
                            <svg class="heart-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/></svg>
                        </button>
                        <a href="product.php?id=<?= $seasonProd['id']; ?>" class="product-img-link">
                            <img src="../uploads/products/<?= e($seasonProd['image']); ?>" alt="<?= e(getLocalized($seasonProd, 'name')); ?>" onerror="this.src='../assets/images/logo_banner.jpg'">
                        </a>
                    </div>

                    <div class="product-body">
                        <div>
                            <div class="product-category-tag"><?= e(getLocalized($seasonProd, 'category_name')); ?></div>
                            <h3 class="product-title">
                                <a href="product.php?id=<?= $seasonProd['id']; ?>"><?= e(getLocalized($seasonProd, 'name')); ?></a>
                            </h3>
                            <p class="product-desc"><?= e(getLocalized($seasonProd, 'description')); ?></p>
                        </div>

                        <div class="product-footer">
                            <div class="price-container">
                                <?php if ($seasonPricing['is_on_sale']): ?>
                                    <span class="price-original"><?= formatPrice($seasonPricing['original_price']); ?></span>
                                    <span class="product-price price-discounted"><?= formatPrice($seasonPricing['current_price']); ?></span>
                                <?php else: ?>
                                    <span class="product-price"><?= formatPrice($seasonPricing['current_price']); ?></span>
                                <?php endif; ?>
                            </div>
                            <a href="product.php?id=<?= $seasonProd['id']; ?>" class="btn btn-primary btn-sm">
                                <?= e(__('view_details', 'Details')); ?>
                            </a>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- 7. Brand Story / About Us Section -->
<section class="brand-story-section">
    <div class="container brand-story-container">
        <div class="brand-story-grid">
            <div class="brand-story-visual">
                <div class="brand-story-img-frame">
                    <img src="../uploads/banners/abtus.png" alt="Sweet Choice Artisan Pastry Prep" class="brand-story-img" onerror="this.src='../assets/images/logo_banner.jpg'">
                </div>
                <div class="brand-story-stat-card">
                    <span class="stat-number">2021</span>
                    <span class="stat-desc"><?= isJapanese() ? '銀座アトリエ創業' : 'Established in Ginza, Tokyo'; ?></span>
                </div>
            </div>

            <div class="brand-story-text">
                <span class="section-tag section-tag-natural"><?= e(__('brand_story_tag', 'Our Artisan Heritage')); ?></span>
                <h2 class="brand-story-title"><?= e(__('brand_story_title', 'The Art of Japanese Pâtisserie')); ?></h2>
                
                <p class="brand-story-lead">
                    <?= e(__('brand_story_p1', 'Born in the heart of Ginza, Sweet Choice blends timeless French pâtisserie techniques with Japan’s deep reverence for pristine seasonal ingredients.')); ?>
                </p>
                <p class="brand-story-body">
                    <?= e(__('brand_story_p2', 'From airy sponge cakes folded with rich Hokkaido fresh dairy to ceremonial grade Kyoto Uji matcha, every creation is baked with mindful sweetness and culinary devotion.')); ?>
                </p>

                <div class="brand-pillars">
                    <div class="brand-pillar">
                        <span class="pillar-num">01</span>
                        <div>
                            <h4><?= e(__('brand_pillar_1_title', 'Hokkaido Fresh Dairy')); ?></h4>
                            <p><?= e(__('brand_pillar_1_desc', 'Pure, unadulterated fresh cream delivering an ethereal, cloud-soft melt.')); ?></p>
                        </div>
                    </div>
                    <div class="brand-pillar">
                        <span class="pillar-num">02</span>
                        <div>
                            <h4><?= e(__('brand_pillar_2_title', 'Kyoto Ceremonial Matcha')); ?></h4>
                            <p><?= e(__('brand_pillar_2_desc', 'Single-origin Uji green tea ground with traditional stone mills.')); ?></p>
                        </div>
                    </div>
                    <div class="brand-pillar">
                        <span class="pillar-num">03</span>
                        <div>
                            <h4><?= e(__('brand_pillar_3_title', 'Mindful Sweetness')); ?></h4>
                            <p><?= e(__('brand_pillar_3_desc', 'Lightly sweetened to allow natural aromatics and delicate textures to shine.')); ?></p>
                        </div>
                    </div>
                </div>

                <div class="brand-story-action">
                    <a href="category.php" class="btn btn-primary">
                        <?= e(__('hero_cta_explore', 'Explore Our Collection')); ?> &rarr;
                    </a>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
