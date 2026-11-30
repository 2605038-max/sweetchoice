<?php
/**
 * Sweet Choice - Your Sweet Matches (Full Recommendation Results Page)
 * Displays ALL desserts matching the customer's selected mood and flavour preferences,
 * preserving the existing recommendation algorithm and ranking.
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tags.php';
require_once __DIR__ . '/../includes/recommendation.php';

$pdo = getDB();
$isJa = isJapanese();

$pageTitle = $isJa ? 'あなたにおすすめのスイーツ (Your Sweet Matches)' : 'Your Sweet Matches';

// Read selected mood & flavour from query parameters (safe fallback if missing)
$rawMood = trim((string)($_GET['mood'] ?? ''));
$rawTaste = trim((string)($_GET['taste'] ?? ''));

$moodSlug = normalizeTagSlug($rawMood);
$tasteSlug = normalizeTagSlug($rawTaste);

if ($moodSlug === '') {
    $activeFeelings = getActiveHomepageTags($pdo, 'feeling');
    $moodSlug = !empty($activeFeelings) ? (string)$activeFeelings[0]['slug'] : 'happy';
}
if ($tasteSlug === '') {
    $activeFlavors = getActiveHomepageTags($pdo, 'flavor');
    $tasteSlug = !empty($activeFlavors) ? (string)$activeFlavors[0]['slug'] : 'cake';
}

// Resolve human-readable localized labels for the selected preferences
$moodTag = getTagBySlug($pdo, $moodSlug);
$tasteTag = getTagBySlug($pdo, $tasteSlug);

$moodLabel = $moodTag
    ? getLocalizedTagName($moodTag)
    : __('mood_' . $moodSlug, ucwords(str_replace('_', ' ', $moodSlug)));
$tasteLabel = $tasteTag
    ? getLocalizedTagName($tasteTag)
    : __('taste_' . $tasteSlug, ucwords(str_replace('_', ' ', $tasteSlug)));

// Reuse the existing recommendation engine to fetch ALL matching products in ranked order
$allMatches = getAllAIDessertRecommendations($pdo, $moodSlug, $tasteSlug);

// Deduplicate defensively by product ID while preserving ranking
$recommendations = [];
$seenIds = [];
foreach ($allMatches as $item) {
    $id = (int)$item['id'];
    if (isset($seenIds[$id])) {
        continue;
    }
    $seenIds[$id] = true;
    $recommendations[] = $item;
}

$totalMatches = count($recommendations);
$isCloseMatchOnly = !empty($recommendations) && (($recommendations[0]['match_type'] ?? 'exact') !== 'exact');

$backToPreviewUrl = 'index.php?mood=' . urlencode($moodSlug) . '&taste=' . urlencode($tasteSlug) . '#ai-recommendation-section';

require_once __DIR__ . '/../includes/header.php';
?>

<section class="sweet-matches-page">
    <div class="container">
        <!-- Top Navigation & Selected Preferences Header -->
        <div class="sweet-matches-header">
            <div class="sweet-matches-top-bar">
                <a href="<?= e($backToPreviewUrl); ?>" class="btn btn-secondary btn-sm sweet-matches-back-btn">
                    &larr; <?= $isJa ? 'おすすめ診断に戻る' : 'Back to Recommendation Preview'; ?>
                </a>
                <span class="sweet-matches-count-pill">
                    <?= $isJa
                        ? sprintf('%d件のおすすめスイーツ', $totalMatches)
                        : sprintf('%d %s Found', $totalMatches, $totalMatches === 1 ? 'Match' : 'Matches'); ?>
                </span>
            </div>

            <div class="sweet-matches-title-block">
                <span class="section-tag section-tag-natural">
                    <?= $isJa ? 'あなたのための厳選セレクション' : 'Personalized Dessert Matches'; ?>
                </span>
                <h1 class="sweet-matches-heading">
                    <?= $isJa ? 'あなたにおすすめのスイーツ' : 'Your Sweet Matches'; ?>
                </h1>
                <p class="sweet-matches-subtitle">
                    <?= $isJa
                        ? 'お選びいただいた気分とテイストに合うスイーツを、おすすめ順ですべて表示しています。'
                        : 'All handcrafted desserts matching your selected mood and flavour profile, ranked from strongest match.'; ?>
                </p>
            </div>

            <!-- Selected Mood & Flavour Summary -->
            <div class="sweet-matches-prefs">
                <div class="sweet-matches-pref-chip">
                    <span class="pref-chip-label"><?= $isJa ? '選択中の気分' : 'Mood'; ?></span>
                    <span class="pref-chip-value"><?= e($moodLabel); ?></span>
                </div>
                <div class="sweet-matches-pref-chip">
                    <span class="pref-chip-label"><?= $isJa ? '選択中のテイスト' : 'Flavour'; ?></span>
                    <span class="pref-chip-value"><?= e($tasteLabel); ?></span>
                </div>
            </div>
        </div>

        <!-- Recommendation Results List -->
        <div class="sweet-matches-list-card">
            <?php if (empty($recommendations)): ?>
                <div class="ai-prompt-placeholder">
                    <div class="ai-placeholder-icon">🍃</div>
                    <p>
                        <?= $isJa
                            ? '条件に一致するデザートが見つかりませんでした。別の気分や味を選んでみてください！'
                            : 'No desserts found matching this pairing. Try another mood or flavour!'; ?>
                    </p>
                    <a href="<?= e($backToPreviewUrl); ?>" class="btn btn-primary btn-sm" style="margin-top:14px;">
                        &larr; <?= $isJa ? 'おすすめ診断に戻る' : 'Back to Recommendation Preview'; ?>
                    </a>
                </div>
            <?php else: ?>
                <div class="ai-result-area">
                    <?php if ($isCloseMatchOnly): ?>
                        <div class="sweet-matches-close-notice">
                            <?= $isJa
                                ? '両方の条件に完全一致する商品が現在ないため、どちらかの条件に合う近いおすすめをご提案しています。'
                                : 'No dessert matched both tags exactly, so here are our closest matches based on your selection.'; ?>
                        </div>
                    <?php endif; ?>

                    <?php foreach ($recommendations as $index => $item):
                        $itemId = (int)$item['id'];
                        $itemName = getLocalized($item, 'name');
                        $itemCategory = getLocalized($item, 'category_name');
                        $itemDescription = trim((string)getLocalized($item, 'description'));
                        $isSoldOut = ($item['availability'] ?? '') === 'sold_out' || (int)($item['stock'] ?? 0) <= 0;
                        $matchType = $item['match_type'] ?? 'exact';
                        $isCloseItem = $isCloseMatchOnly || $matchType === 'close';
                    ?>
                        <div class="ai-result-card <?= $index === 0 ? 'ai-result-primary' : ''; ?>">
                            <img src="../uploads/products/<?= e($item['image']); ?>"
                                 alt="<?= e($itemName); ?>"
                                 class="ai-result-img"
                                 onerror="this.src='../assets/images/logo_banner.jpg'">
                            <div class="ai-result-info">
                                <div>
                                    <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:4px; gap:8px;">
                                        <span class="product-category-tag"><?= e($itemCategory); ?></span>
                                        <?php if ($isCloseItem): ?>
                                            <span class="badge" style="background:#FFF3E6; color:#8A562E; font-weight:700;">
                                                <?= $isJa ? '✦ 近いおすすめ' : '✦ Close Match'; ?>
                                            </span>
                                        <?php elseif ($index === 0): ?>
                                            <span class="badge" style="background:#FFF0F2; color:var(--color-deep-plum); font-weight:700;">
                                                <?= $isJa ? '★ ベストマッチ' : '★ Best Match'; ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <h3 class="ai-result-name">
                                        <a href="product.php?id=<?= $itemId; ?>" style="color:inherit; text-decoration:none;">
                                            <?= e($itemName); ?>
                                        </a>
                                    </h3>
                                    <div class="ai-result-price"><?= formatPrice((int)$item['price']); ?></div>
                                    <?php if ($itemDescription !== ''): ?>
                                        <div class="ai-result-reason"><?= e($itemDescription); ?></div>
                                    <?php endif; ?>
                                </div>
                                <div class="ai-result-actions">
                                    <a href="product.php?id=<?= $itemId; ?>" class="btn btn-secondary btn-sm">
                                        <?= e(__('view_details', 'Details')); ?>
                                    </a>
                                    <?php if (!$isSoldOut): ?>
                                        <form action="cart.php" method="POST" style="display:inline; margin:0;">
                                            <input type="hidden" name="action" value="add">
                                            <input type="hidden" name="product_id" value="<?= $itemId; ?>">
                                            <input type="hidden" name="quantity" value="1">
                                            <button type="submit" class="btn btn-primary btn-sm">
                                                <?= e(__('add_to_cart', 'Add to Cart')); ?>
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <span class="badge badge-sold-out"><?= e(__('out_of_stock', 'Sold Out')); ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="ai-bottom-actions">
                    <a href="<?= e($backToPreviewUrl); ?>" class="btn btn-secondary">
                        &larr; <?= $isJa ? 'おすすめ診断に戻る' : 'Back to Recommendation Preview'; ?>
                    </a>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
