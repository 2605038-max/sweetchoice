<?php
/**
 * Sweet Choice - Product Details Page
 * Displays full dessert information, ingredients, allergies, customizations, reviews, and dynamic cart addition.
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/pairings.php';

$pdo = getDB();
$productId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : 0;

if ($productId <= 0) {
    header("Location: category.php");
    exit;
}

// Fetch product details
$stmt = $pdo->prepare("SELECT p.*, c.name_en AS category_name_en, c.name_ja AS category_name_ja 
                    FROM products p 
                    JOIN categories c ON p.category_id = c.id 
                    WHERE p.id = ?");
$stmt->execute([$productId]);
$product = $stmt->fetch();

if (!$product) {
    header("Location: category.php");
    exit;
}

// Fetch ingredients
$ingStmt = $pdo->prepare("SELECT * FROM product_ingredients WHERE product_id = ? ORDER BY id ASC");
$ingStmt->execute([$productId]);
$ingredients = $ingStmt->fetchAll();

// Fetch allergies
$algStmt = $pdo->prepare("SELECT * FROM product_allergies WHERE product_id = ? ORDER BY id ASC");
$algStmt->execute([$productId]);
$allergies = $algStmt->fetchAll();

// Fetch customizations grouped by group_name
$custStmt = $pdo->prepare("SELECT * FROM product_customizations WHERE product_id = ? ORDER BY id ASC");
$custStmt->execute([$productId]);
$rawCustomizations = $custStmt->fetchAll();

$customGroups = [];
foreach ($rawCustomizations as $cust) {
    $groupName = isJapanese() ? $cust['group_name_ja'] : $cust['group_name_en'];
    $customGroups[$groupName][] = $cust;
}

// Fetch approved reviews (newest first)
$revStmt = $pdo->prepare("
    SELECT r.*, u.name AS user_name
    FROM reviews r
    JOIN users u ON r.user_id = u.id
    WHERE r.product_id = ? AND r.is_approved = 1
    ORDER BY r.created_at DESC, r.id DESC
");
$revStmt->execute([$productId]);
$reviews = $revStmt->fetchAll();

$reviewCount = count($reviews);
$averageRating = 0.0;
if ($reviewCount > 0) {
    $ratingSum = 0;
    foreach ($reviews as $revItem) {
        $ratingSum += (int)$revItem['rating'];
    }
    $averageRating = round($ratingSum / $reviewCount, 1);
}

// Fetch bidirectional pairings for this product (dessert <-> drink)
$isCurrentDrink = isDrinkProduct($pdo, $productId);
$pairings = getProductPairings($pdo, $productId, 4);

// Check logged-in customer & whether they already submitted a review for this product
$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
$isLoggedInCustomer = ($userId > 0);
$userReview = null;
if ($isLoggedInCustomer) {
    $userRevStmt = $pdo->prepare("SELECT * FROM reviews WHERE product_id = ? AND user_id = ? LIMIT 1");
    $userRevStmt->execute([$productId, $userId]);
    $userReview = $userRevStmt->fetch() ?: null;
}

// One-time inline feedback message inside the review section after submit/edit/delete
$reviewFeedback = $_SESSION['review_feedback'] ?? null;
unset($_SESSION['review_feedback']);

$pageTitle = getLocalized($product, 'name');
require_once __DIR__ . '/../includes/header.php';

$isFavorited = isProductFavorited($pdo, $productId);
$isSoldOut = ($product['availability'] === 'sold_out' || (int)$product['stock'] <= 0);
?>

<div class="container" style="padding: 40px 20px;">
    <!-- Breadcrumb -->
    <div style="font-size:0.88rem; color:var(--color-secondary-text); margin-bottom:24px;">
        <a href="index.php"><?= e(__('nav_home', 'Home')); ?></a> &gt; 
        <a href="category.php"><?= e(__('nav_category', 'Category')); ?></a> &gt; 
        <a href="category.php?category=<?= $product['category_id']; ?>"><?= e(getLocalized($product, 'category_name')); ?></a> &gt; 
        <span style="color:var(--color-deep-text); font-weight:600;"><?= e(getLocalized($product, 'name')); ?></span>
    </div>

    <div class="product-detail-layout">
        <!-- Left: Product Image -->
        <div class="product-gallery">
            <div class="product-gallery-main">
                <img src="../uploads/products/<?= e($product['image']); ?>" alt="<?= e(getLocalized($product, 'name')); ?>" onerror="this.src='../assets/images/logo_banner.jpg'">
            </div>
            <div style="margin-top:16px; display:flex; justify-content:space-between; align-items:center;">
                <div>
                    <?= renderAvailabilityBadge($product['availability']); ?>
                    <?php if ($product['is_popular']): ?>
                        <span class="badge" style="background:#FFF0F2; color:var(--color-deep-plum);">POPULAR</span>
                    <?php endif; ?>
                </div>
                <button type="button" class="btn btn-secondary btn-sm btn-favorite <?= $isFavorited ? 'active' : ''; ?>" data-product-id="<?= $productId; ?>" style="position:static; width:auto; border-radius:var(--radius-full); padding:6px 16px;">
                    ♥ <?= $isFavorited ? e(__('remove_from_favorites', 'Favorited')) : e(__('add_to_favorites', 'Save to Favorites')); ?>
                </button>
            </div>
        </div>

        <!-- Right: Information & Customization Form -->
        <div class="product-info-panel">
            <div class="product-category-tag"><?= e(getLocalized($product, 'category_name')); ?></div>
            <h1><?= e(getLocalized($product, 'name')); ?></h1>

            <div class="price-stock-row">
                <div>
                    <div class="detail-price" id="dynamic-total-price"><?= formatPrice((int)$product['price']); ?></div>
                </div>
                <div style="font-size:0.9rem; color:var(--color-secondary-text);">
                    <?php if ($isSoldOut): ?>
                        <span style="color:var(--color-danger); font-weight:700;"><?= e(__('out_of_stock', 'Sold Out')); ?></span>
                    <?php elseif ((int)$product['stock'] <= 5): ?>
                        <span style="color:#A36B28; font-weight:600;"><?= e(__('almost_out_of_stock', isJapanese() ? '残りわずか' : 'Almost out of stock')); ?></span>
                    <?php endif; ?>
                </div>
            </div>

            <p style="font-size:1.05rem; line-height:1.7; color:var(--color-secondary-text); margin-bottom:24px;">
                <?= e(getLocalized($product, 'description')); ?>
            </p>

            <!-- Ingredients -->
            <?php if (!empty($ingredients)): ?>
                <div class="ingredients-box">
                    <div class="box-title"><?= e(__('ingredients_heading', 'Artisanal Ingredients')); ?></div>
                    <div class="ingredient-tags">
                        <?php foreach ($ingredients as $ing): ?>
                            <span class="ingredient-tag"><?= e(isJapanese() ? $ing['ingredient_ja'] : $ing['ingredient_en']); ?></span>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Allergy Information -->
            <div class="allergy-box">
                <div class="box-title"> <?= e(__('allergy_heading', 'Allergy Information')); ?></div>
                <?php if (!empty($allergies)): ?>
                    <div class="allergy-alert">
                        <strong><?= e(__('allergy_warning', 'Contains allergens: ')); ?></strong>
                        <?php 
                        $alList = array_map(function($a) {
                            return isJapanese() ? $a['allergy_ja'] : $a['allergy_en'];
                        }, $allergies);
                        echo e(implode(', ', $alList));
                        ?>
                    </div>
                <?php else: ?>
                    <p style="font-size:0.88rem; color:var(--color-secondary-text); margin:0;">
                        <?= e(__('allergy_none', 'No major common allergens reported.')); ?>
                    </p>
                <?php endif; ?>
            </div>

            <!-- Order & Customization Form -->
            <form action="cart.php" method="POST" id="product-order-form" data-base-price="<?= (int)$product['price']; ?>">
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="product_id" value="<?= $productId; ?>">

                <?php if (!empty($customGroups)):
                    $defaultSelectionLabels = [];
                    foreach ($customGroups as $gOpts) {
                        foreach ($gOpts as $oIdx => $oRow) {
                            if ($oRow['is_default'] || $oIdx === 0) {
                                $defaultSelectionLabels[] = isJapanese() ? $oRow['option_name_ja'] : $oRow['option_name_en'];
                                break;
                            }
                        }
                    }
                ?>
                    <div class="customization-section is-collapsible" id="customization-section">
                        <button type="button"
                                class="customization-toggle"
                                id="customization-toggle-btn"
                                aria-expanded="false"
                                aria-controls="customization-options-body">
                            <span class="customization-toggle-left">
                                <span class="customization-toggle-title"><?= e(__('customization_heading', 'Customize Your Treat')); ?></span>
                                <?php if (!empty($defaultSelectionLabels)): ?>
                                    <span class="customization-selected-summary" id="customization-selected-summary">
                                        <?= e(implode(' / ', $defaultSelectionLabels)); ?>
                                    </span>
                                <?php endif; ?>
                            </span>
                            <span class="customization-toggle-icon" aria-hidden="true">&#9662;</span>
                        </button>

                        <div class="customization-body" id="customization-options-body" style="display:none;">
                            <?php foreach ($customGroups as $groupName => $options): ?>
                                <div class="custom-group">
                                    <div class="custom-group-title"><?= e($groupName); ?>:</div>
                                    <div class="custom-options-row">
                                        <?php foreach ($options as $optIdx => $opt): 
                                            $optName = isJapanese() ? $opt['option_name_ja'] : $opt['option_name_en'];
                                            $extra = (int)$opt['price_extra'];
                                            $isChecked = ($opt['is_default'] || $optIdx === 0);
                                        ?>
                                            <label class="custom-option-label">
                                                <input type="radio" 
                                                    name="custom[<?= e($opt['group_name_en']); ?>]" 
                                                    value="<?= e($opt['id']); ?>" 
                                                    class="custom-radio" 
                                                    data-extra-price="<?= $extra; ?>"
                                                    data-option-name="<?= e($optName); ?>"
                                                    <?= $isChecked ? 'checked' : ''; ?>>
                                                <span><?= e($optName); ?></span>
                                                <?php if ($extra > 0): ?>
                                                    <span class="extra-price-tag">+<?= formatPrice($extra); ?></span>
                                                <?php endif; ?>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Quantity and Add to Cart Button -->
                <div style="display:flex; gap:16px; align-items:center; margin-top:24px;">
                    <?php if (!$isSoldOut): ?>
                        <div class="qty-control">
                            <button type="button" class="qty-btn qty-minus" aria-label="Decrease">&minus;</button>
                            <input type="number" name="quantity" value="1" min="1" max="<?= $product['stock']; ?>" class="qty-input" readonly>
                            <button type="button" class="qty-btn qty-plus" aria-label="Increase">+</button>
                        </div>
                        <button type="submit" class="btn btn-primary btn-lg" style="flex:1;">
                            <?= e(__('add_to_cart', 'Add to Cart')); ?>
                        </button>
                    <?php else: ?>
                        <button type="button" class="btn btn-secondary btn-lg btn-block" disabled style="opacity:0.6; cursor:not-allowed;">
                            <?= e(__('out_of_stock', 'Currently Sold Out')); ?>
                        </button>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <!-- Customer Reviews & Star Ratings Section -->
    <section id="reviews-section" class="reviews-section">
        <div class="reviews-header">
            <h2 class="reviews-section-title"><?= e(__('customer_reviews', isJapanese() ? 'お客様のレビュー' : 'Customer Reviews')); ?></h2>
            <div class="reviews-header-action">
                <?php if ($isLoggedInCustomer && !$userReview): ?>
                    <button type="button"
                            id="toggle-review-form-btn"
                            class="btn btn-secondary btn-sm"
                            aria-expanded="false"
                            aria-controls="review-form">
                        <?= e(__('write_review', isJapanese() ? 'レビューを書く' : 'Write a Review')); ?>
                    </button>
                <?php elseif (!$isLoggedInCustomer): ?>
                    <a href="login.php" class="btn btn-secondary btn-sm">
                        <?= e(isJapanese() ? 'ログインしてレビューを書く' : 'Log in to Write a Review'); ?>
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <?php if (is_array($reviewFeedback) && !empty($reviewFeedback['message'])): ?>
            <div class="alert alert-<?= e($reviewFeedback['type'] ?? 'info'); ?> reviews-feedback-alert" role="status">
                <span><?= e($reviewFeedback['message']); ?></span>
                <button type="button" class="reviews-alert-close" onclick="this.parentElement.remove();" aria-label="Close">&times;</button>
            </div>
        <?php endif; ?>

        <!-- Minimal Rating Summary & Interactive 5-Star Review Post Widget -->
        <?php $existingUserRating = ($isLoggedInCustomer && $userReview) ? max(1, min(5, (int)$userReview['rating'])) : 0; ?>
        <div class="reviews-overview-box">
            <div class="reviews-overview-meta">
                <span class="reviews-avg-number"><?= $reviewCount > 0 ? number_format($averageRating, 1) : '0.0'; ?></span>
                <span class="reviews-avg-denom">/ 5</span>
                <span class="reviews-count-text">
                    <?= isJapanese()
                        ? sprintf('（全 %d 件のレビュー）', $reviewCount)
                        : sprintf('(%d %s)', $reviewCount, $reviewCount === 1 ? 'review' : 'reviews'); ?>
                </span>
            </div>

            <div class="review-star-filter"
                 data-review-post-stars
                 data-logged-in="<?= $isLoggedInCustomer ? '1' : '0'; ?>"
                 data-has-reviewed="<?= $userReview ? '1' : '0'; ?>"
                 data-user-review-id="<?= $userReview ? (int)$userReview['id'] : 0; ?>"
                 data-initial-rating="<?= $existingUserRating; ?>"
                 role="radiogroup"
                 aria-label="<?= e(__('rating', isJapanese() ? '評価を選択' : 'Select Rating')); ?>">
                <?php for ($s = 1; $s <= 5; $s++): ?>
                    <button type="button"
                            class="review-filter-star <?= ($existingUserRating > 0 && $s <= $existingUserRating) ? 'is-selected' : ''; ?>"
                            data-post-star="<?= $s; ?>"
                            role="radio"
                            aria-checked="<?= ($existingUserRating === $s) ? 'true' : 'false'; ?>"
                            aria-label="<?= e(isJapanese() ? "★{$s} を選択" : "Rate {$s} out of 5 stars"); ?>">★</button>
                <?php endfor; ?>
            </div>

            <div class="review-filter-status" data-review-post-status>
                <span class="review-filter-status-text" data-review-post-label>
                    <?php if (!$isLoggedInCustomer): ?>
                        <?= e(isJapanese() ? '星をクリックして評価（ログインが必要です）' : 'Click a star to rate this dessert (login required)'); ?>
                    <?php elseif ($userReview): ?>
                        <?= e(isJapanese()
                            ? "あなたの評価：★{$existingUserRating}（{$existingUserRating} / 5）— 星をクリックして変更できます"
                            : "Your Rating: {$existingUserRating} / 5 — Click a star to edit"); ?>
                    <?php else: ?>
                        <?= e(isJapanese() ? '星をクリックして評価・レビューを投稿' : 'Click a star to rate and post a review'); ?>
                    <?php endif; ?>
                </span>
            </div>

            <?php if (!$isLoggedInCustomer): ?>
                <div class="review-guest-inline-prompt" data-review-guest-prompt style="display:none;">
                    <span><?= e(isJapanese() ? 'レビューを投稿するにはログインしてください。' : 'Please log in to submit your rating and review.'); ?></span>
                    <a href="login.php" class="btn btn-primary btn-sm"><?= e(__('nav_login', isJapanese() ? 'ログイン' : 'Login')); ?></a>
                </div>
            <?php endif; ?>
        </div>

        <!-- Review Submission Form (Opens when customer clicks a star or 「レビューを書く」) -->
        <?php if ($isLoggedInCustomer && !$userReview): ?>
            <div id="review-form" class="review-form-card" style="display:none;">
                <div class="review-form-header">
                    <h3 class="review-form-title"><?= e(__('write_review', isJapanese() ? 'レビューを書く' : 'Write a Review')); ?></h3>
                    <button type="button" class="review-form-close" id="close-review-form-btn" aria-label="<?= e(isJapanese() ? '閉じる' : 'Close'); ?>">&times;</button>
                </div>
                <form action="api/review.php" method="POST" class="review-submit-form" data-review-create-form novalidate>
                    <input type="hidden" name="action" value="create">
                    <input type="hidden" name="product_id" value="<?= $productId; ?>">
                    <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
                    <input type="hidden" name="rating" id="review-rating-input" value="">

                    <div class="review-form-error" data-review-create-error style="display:none;" role="alert"></div>

                    <div class="review-selected-summary" id="review-selected-summary">
                        <?= e(isJapanese() ? '上の星をクリックして評価（1〜5）を選択してください。' : 'Click a star above to select your rating (1–5).'); ?>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="review-comment-input">
                            <?= e(__('your_review', isJapanese() ? 'レビューを書く' : 'Write a Review')); ?>
                            <span class="review-optional-tag"><?= e(isJapanese() ? '（任意）' : '(Optional)'); ?></span>
                        </label>
                        <textarea id="review-comment-input"
                                  name="comment"
                                  rows="3"
                                  maxlength="1000"
                                  class="form-control"
                                  placeholder="<?= e(isJapanese() ? 'ご感想があればご記入ください（星の評価だけでも投稿できます）...' : 'Share your thoughts (optional — you can also submit a star rating only)...'); ?>"></textarea>
                    </div>

                    <div class="review-form-actions">
                        <button type="submit" class="btn btn-primary">
                            <?= e(__('submit_review', isJapanese() ? 'レビューを投稿する' : 'Submit Review')); ?>
                        </button>
                        <button type="button" class="btn btn-secondary btn-sm" id="cancel-review-form-btn">
                            <?= e(isJapanese() ? 'キャンセル' : 'Cancel'); ?>
                        </button>
                    </div>
                </form>
            </div>
        <?php elseif ($isLoggedInCustomer && $userReview): ?>
            <div class="review-status-notice">
                <?= e(isJapanese()
                    ? 'この商品のレビューは投稿済みです。上の星または下のレビューカードから編集・削除できます。'
                    : 'You have already reviewed this dessert. Click a star above or edit/delete your review below.'); ?>
            </div>
        <?php endif; ?>

        <!-- Individual Customer Reviews List (Newest First) -->
        <?php if (empty($reviews)): ?>
            <div class="reviews-empty-state">
                <p><?= e(__('no_reviews_yet', isJapanese() ? 'まだレビューがありません。最初のご感想をぜひお聞かせください！' : 'No reviews yet for this dessert. Be the first to share your thoughts!')); ?></p>
            </div>
        <?php else: ?>
            <div class="reviews-empty-state reviews-filter-empty" data-review-filter-empty style="display:none;">
                <p data-review-filter-empty-text></p>
                <button type="button" class="review-filter-reset-link" data-review-filter-reset>
                    <?= e(isJapanese() ? 'すべてのレビューを表示' : 'Show all reviews'); ?>
                </button>
            </div>

            <div class="reviews-grid" data-reviews-grid>
                <?php foreach ($reviews as $rev):
                    $isOwnReview = ($isLoggedInCustomer && (int)$rev['user_id'] === $userId);
                    $revRating = max(1, min(5, (int)$rev['rating']));
                    $hasComment = trim((string)($rev['comment'] ?? '')) !== '';
                ?>
                    <article class="review-card <?= $isOwnReview ? 'is-own-review' : ''; ?>"
                             data-review-card="<?= (int)$rev['id']; ?>"
                             data-review-rating="<?= $revRating; ?>"
                             data-has-comment="<?= $hasComment ? '1' : '0'; ?>">
                        <div class="review-card-header">
                            <div class="review-author-wrap">
                                <strong class="review-author-name"><?= e($rev['user_name']); ?></strong>
                                <?php if ($isOwnReview): ?>
                                    <span class="review-own-badge"><?= e(isJapanese() ? 'あなたのレビュー' : 'Your Review'); ?></span>
                                <?php endif; ?>
                                <?php if (!empty($rev['order_id'])): ?>
                                    <span class="badge badge-available review-verified-badge"><?= e(__('review_verified', isJapanese() ? '購入者認証済み' : 'Verified Buyer')); ?></span>
                                <?php endif; ?>
                            </div>
                            <time class="review-date" datetime="<?= e(date('Y-m-d', strtotime($rev['created_at']))); ?>">
                                <?= date('Y/m/d', strtotime($rev['created_at'])); ?>
                            </time>
                        </div>

                        <div class="review-card-rating">
                            <?= renderStars((float)$revRating); ?>
                            <span class="review-card-rating-num"><?= $revRating; ?>/5</span>
                        </div>

                        <div class="review-card-view" data-review-view>
                            <?php if ($hasComment): ?>
                                <p class="review-card-comment"><?= nl2br(e($rev['comment'])); ?></p>
                            <?php endif; ?>

                            <?php if ($isOwnReview): ?>
                                <div class="review-card-actions">
                                    <button type="button" class="btn btn-secondary btn-sm review-action-btn" data-review-edit-open>
                                        <?= e(isJapanese() ? '編集' : 'Edit'); ?>
                                    </button>
                                    <form action="api/review.php" method="POST" style="margin:0;"
                                          onsubmit="return confirm('<?= e(isJapanese() ? 'このレビューを削除してもよろしいですか？' : 'Are you sure you want to delete your review?'); ?>');">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="review_id" value="<?= (int)$rev['id']; ?>">
                                        <input type="hidden" name="product_id" value="<?= $productId; ?>">
                                        <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
                                        <button type="submit" class="btn btn-secondary btn-sm review-action-btn review-delete-btn">
                                            <?= e(isJapanese() ? '削除' : 'Delete'); ?>
                                        </button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if ($isOwnReview): ?>
                            <form action="api/review.php" method="POST" class="review-edit-form" data-review-edit-form style="display:none;">
                                <input type="hidden" name="action" value="update">
                                <input type="hidden" name="review_id" value="<?= (int)$rev['id']; ?>">
                                <input type="hidden" name="product_id" value="<?= $productId; ?>">
                                <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">

                                <div class="form-group" style="margin-bottom:12px;">
                                    <label class="form-label"><?= e(__('rating', isJapanese() ? '評価を選択' : 'Select Rating')); ?></label>
                                    <div class="star-picker" data-star-picker role="radiogroup" aria-label="<?= e(__('rating', isJapanese() ? '評価を選択' : 'Select Rating')); ?>">
                                        <input type="hidden" name="rating" value="<?= $revRating; ?>" data-star-input>
                                        <?php for ($s = 1; $s <= 5; $s++): ?>
                                            <button type="button"
                                                    class="star-picker-btn <?= $s <= $revRating ? 'is-selected' : ''; ?>"
                                                    data-star-value="<?= $s; ?>"
                                                    role="radio"
                                                    aria-checked="<?= $s === $revRating ? 'true' : 'false'; ?>"
                                                    aria-label="<?= $s; ?> / 5">★</button>
                                        <?php endfor; ?>
                                        <span class="star-picker-value" data-star-label><?= $revRating; ?> / 5</span>
                                    </div>
                                </div>

                                <div class="form-group" style="margin-bottom:12px;">
                                    <label class="form-label">
                                        <?= e(__('your_review', isJapanese() ? 'レビューを書く' : 'Write a Review')); ?>
                                        <span class="review-optional-tag"><?= e(isJapanese() ? '（任意）' : '(Optional)'); ?></span>
                                    </label>
                                    <textarea name="comment" rows="3" maxlength="1000" class="form-control"><?= e($rev['comment']); ?></textarea>
                                </div>

                                <div class="review-card-actions">
                                    <button type="submit" class="btn btn-primary btn-sm review-action-btn">
                                        <?= e(isJapanese() ? '変更を保存' : 'Save Changes'); ?>
                                    </button>
                                    <button type="button" class="btn btn-secondary btn-sm review-action-btn" data-review-edit-cancel>
                                        <?= e(isJapanese() ? 'キャンセル' : 'Cancel'); ?>
                                    </button>
                                </div>
                            </form>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- Bidirectional Pairing Recommendations Section -->
    <?php if (!empty($pairings)): ?>
        <section class="pairing-section" style="margin-top:50px; padding:32px; background:#FFFDFD; border:1px solid var(--color-dusty-rose); border-radius:var(--radius-lg); box-shadow:var(--shadow-sm);">
            <div style="display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:16px; margin-bottom:24px;">
                <div>
                    <span class="badge" style="background:#FFE6EB; color:#C44569; font-weight:700; margin-bottom:8px; display:inline-block; font-size:0.78rem; letter-spacing:0.5px;">
                        <?= e(__('pairing_section_badge', 'PERFECT PAIRING')); ?>
                    </span>
                    <h2 style="font-size:1.6rem; color:var(--color-deep-text); margin:0 0 6px 0;">
                        <?= $isCurrentDrink ? e(__('pairing_desserts_title', 'Recommended Cakes for This Drink')) : e(__('pairing_drinks_title', 'Recommended Drinks for This Cake')); ?>
                    </h2>
                    <p style="color:var(--color-secondary-text); font-size:0.92rem; margin:0 0 6px 0;">
                        <?= $isCurrentDrink ? e(__('pairing_desserts_subtitle', 'Curated cakes crafted to pair with this drink. Add both to your cart to unlock the bundle discount.')) : e(__('pairing_drinks_subtitle', 'Curated beverages that complement this cake. Add both to your cart to unlock the bundle discount.')); ?>
                    </p>
                    <p style="color:#8B4A59; font-size:0.82rem; font-weight:600; margin:0;">
                        <?= e(__('pairing_bundle_rule_hint', 'Bundle discount applies automatically when both paired items are in your cart.')); ?>
                    </p>
                </div>
            </div>

            <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(265px, 1fr)); gap:20px;">
                <?php foreach ($pairings as $paired): 
                    $isPairedFav = isProductFavorited($pdo, (int)$paired['id']);
                    $bundleInfo = $paired['bundle'] ?? ['is_eligible' => false, 'discount_amount' => 0, 'discount_percent' => 0, 'bundle_total' => 0];
                    $pairNote = isJapanese() ? ($paired['pairing_note_ja'] ?? '') : ($paired['pairing_note_en'] ?? '');
                ?>
                    <div class="product-card" style="display:flex; flex-direction:column; justify-content:space-between; border-color:<?= !empty($bundleInfo['is_eligible']) ? 'var(--color-dusty-rose)' : 'var(--color-border)'; ?>;">
                        <div class="product-img-wrapper" style="position:relative;">
                            <div class="product-badges">
                                <?php if (!empty($bundleInfo['is_eligible'])): ?>
                                    <span class="badge" style="background:#FF477E; color:#FFFFFF; font-weight:700; font-size:0.72rem; box-shadow:0 2px 6px rgba(255,71,126,0.3);">
                                        <?= sprintf(e(__('pairing_bundle_badge', 'Bundle: Save %s')), formatPrice($bundleInfo['discount_amount'])); ?>
                                    </span>
                                <?php endif; ?>
                                <?= renderAvailabilityBadge($paired['availability']); ?>
                            </div>
                            <button type="button" class="btn-favorite <?= $isPairedFav ? 'active' : ''; ?>" data-product-id="<?= $paired['id']; ?>" title="Favorite" aria-label="Favorite"><svg class="heart-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/></svg></button>
                            <a href="product.php?id=<?= $paired['id']; ?>">
                                <img src="../uploads/products/<?= e($paired['image']); ?>" alt="<?= e(getLocalized($paired, 'name')); ?>" onerror="this.src='../assets/images/logo_banner.jpg'" style="aspect-ratio:4/3; object-fit:cover; width:100%;">
                            </a>
                        </div>

                        <div class="product-body" style="padding:16px; display:flex; flex-direction:column; flex:1; justify-content:space-between;">
                            <div>
                                <div class="product-category-tag" style="font-size:0.78rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--color-muted-plum);">
                                    <?= e(getLocalized($paired, 'category_name')); ?>
                                </div>
                                <h3 class="product-title" style="font-size:1.05rem; margin:4px 0 8px 0; font-weight:600;">
                                    <a href="product.php?id=<?= $paired['id']; ?>"><?= e(getLocalized($paired, 'name')); ?></a>
                                </h3>
                                <?php if (!empty($pairNote)): ?>
                                    <p style="font-size:0.82rem; color:#7A3D4D; background:#FDF3F5; border-left:3px solid var(--color-dusty-rose); padding:6px 10px; border-radius:4px; margin-bottom:10px; line-height:1.45;">
                                        <?= e($pairNote); ?>
                                    </p>
                                <?php elseif (!empty($paired['description_en'])): ?>
                                    <p class="product-desc" style="font-size:0.85rem; color:var(--color-secondary-text); margin-bottom:10px; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden;">
                                        <?= e(getLocalized($paired, 'description')); ?>
                                    </p>
                                <?php endif; ?>

                                <?php if (!empty($bundleInfo['is_eligible'])): ?>
                                    <div style="font-size:0.78rem; color:#2E7D32; font-weight:600; margin-bottom:6px;">
                                        <?= isJapanese()
                                            ? '2点合計 ' . formatPrice($bundleInfo['bundle_total']) . '（セット割 -' . formatPrice($bundleInfo['discount_amount']) . '）'
                                            : 'Pair total: ' . formatPrice($bundleInfo['bundle_total']) . ' (Save ' . formatPrice($bundleInfo['discount_amount']) . ' together)'; ?>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div class="product-footer" style="margin-top:10px; padding-top:12px; border-top:1px dashed var(--color-border-light); display:flex; flex-direction:column; gap:10px;">
                                <div style="display:flex; align-items:center; justify-content:space-between; width:100%;">
                                    <div>
                                        <span style="font-size:1.15rem; font-weight:700; color:var(--color-deep-plum);">
                                            <?= formatPrice((int)$paired['price']); ?>
                                        </span>
                                    </div>

                                    <a href="product.php?id=<?= $paired['id']; ?>" class="btn btn-secondary btn-sm" style="padding:5px 10px; font-size:0.78rem;">
                                        <?= e(__('view_details', 'Details')); ?>
                                    </a>
                                </div>

                                <div style="display:flex; gap:6px; width:100%;">
                                    <form action="cart.php" method="POST" style="margin:0; flex:1;">
                                        <input type="hidden" name="action" value="add">
                                        <input type="hidden" name="product_id" value="<?= $paired['id']; ?>">
                                        <input type="hidden" name="quantity" value="1">
                                        <button type="submit" class="btn btn-secondary btn-sm btn-block" style="font-size:0.78rem; padding:0 8px;">
                                            <?= e(__('pairing_add_pairing', '+ Add to Cart')); ?>
                                        </button>
                                    </form>
                                    <?php if (!$isSoldOut): ?>
                                        <form action="cart.php" method="POST" style="margin:0; flex:1;">
                                            <input type="hidden" name="action" value="add_bundle">
                                            <input type="hidden" name="product_id" value="<?= $productId; ?>">
                                            <input type="hidden" name="paired_product_id" value="<?= $paired['id']; ?>">
                                            <button type="submit" class="btn btn-primary btn-sm btn-block" style="font-size:0.78rem; padding:0 8px;">
                                                <?= e(__('pairing_add_bundle', '+ Add Both (Bundle)')); ?>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
