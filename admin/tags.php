<?php
/**
 * Sweet Choice - Admin Recommendation Tags Management
 * Manages bilingual tags (EN / JA), Feeling/Flavor/Unassigned categorization,
 * live active in-stock product counts, homepage visibility toggles with guardrails,
 * and duplicate tag merging.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/tags.php';
require_once __DIR__ . '/lang.php';

$pdo = getDB();
requireAdmin('login.php');

// Handle AJAX API requests cleanly before rendering HTML
$isAjax = (
    (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
    || (($_POST['ajax'] ?? '') === '1')
);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($csrf)) {
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => adminT('Invalid CSRF token. Please refresh the page.', '無効なCSRFトークンです。ページを再読み込みしてください。')], JSON_UNESCAPED_UNICODE);
            exit;
        }
        setFlash('danger', adminT('Invalid CSRF token. Please try again.', '無効なCSRFトークンです。再度お試しください。'));
        header('Location: tags.php');
        exit;
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'toggle_visibility') {
        $tagId = (int)($_POST['tag_id'] ?? 0);
        $isActive = !empty($_POST['is_active']) && $_POST['is_active'] !== '0';
        $res = updateTagVisibility($pdo, $tagId, $isActive);

        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($res, JSON_UNESCAPED_UNICODE);
            exit;
        }
        setFlash($res['success'] ? 'success' : 'danger', $res['success']
            ? adminT('Tag visibility updated.', 'タグの表示設定を更新しました。')
            : ($res['error'] ?? adminT('Failed to update visibility.', '表示設定の更新に失敗しました。')));
        header('Location: tags.php');
        exit;
    }

    if ($action === 'update_category') {
        $tagId = (int)($_POST['tag_id'] ?? 0);
        $category = trim((string)($_POST['category'] ?? 'unassigned'));
        $res = updateTagCategory($pdo, $tagId, $category);

        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($res, JSON_UNESCAPED_UNICODE);
            exit;
        }
        setFlash($res['success'] ? 'success' : 'danger', $res['success']
            ? adminT('Tag category updated.', 'タグのカテゴリーを更新しました。')
            : ($res['error'] ?? adminT('Failed to update category.', 'カテゴリーの更新に失敗しました。')));
        header('Location: tags.php');
        exit;
    }

    if ($action === 'update_names') {
        $tagId = (int)($_POST['tag_id'] ?? 0);
        $nameEn = trim((string)($_POST['name_en'] ?? ''));
        $nameJa = trim((string)($_POST['name_ja'] ?? ''));
        $res = updateTagNames($pdo, $tagId, $nameEn, $nameJa);

        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($res, JSON_UNESCAPED_UNICODE);
            exit;
        }
        setFlash($res['success'] ? 'success' : 'danger', $res['success']
            ? adminT('Tag label updated.', 'タグラベルを更新しました。')
            : ($res['error'] ?? adminT('Failed to update label.', 'タグラベルの更新に失敗しました。')));
        header('Location: tags.php');
        exit;
    }

    if ($action === 'create_tag') {
        $nameEn = trim((string)($_POST['name_en'] ?? ''));
        $nameJa = trim((string)($_POST['name_ja'] ?? ''));
        $category = trim((string)($_POST['category'] ?? 'flavor'));
        if (!in_array($category, ['feeling', 'flavor', 'unassigned'], true)) {
            $category = 'unassigned';
        }
        // New tags always start with is_active = 0
        $res = createTag($pdo, $nameEn, $nameJa, $category, 0);

        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($res, JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($res['success']) {
            $labelStr = formatTagBilingualLabel($res['tag']);
            $msg = !empty($res['existed'])
                ? adminT("Tag already existed and was reused: {$labelStr}", "既存のタグを再利用しました: {$labelStr}")
                : adminT("New tag created (inactive by default): {$labelStr}", "新しいタグを作成しました（初期設定は非表示）: {$labelStr}");
            setFlash('success', $msg);
        } else {
            setFlash('danger', $res['error'] ?? adminT('Failed to create tag.', 'タグの作成に失敗しました。'));
        }
        header('Location: tags.php');
        exit;
    }

    if ($action === 'merge_tags') {
        $sourceId = (int)($_POST['source_tag_id'] ?? 0);
        $targetId = (int)($_POST['target_tag_id'] ?? 0);
        $res = mergeTags($pdo, $sourceId, $targetId);

        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($res, JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($res['success']) {
            setFlash('success', adminT(
                "Merged \"{$res['source_label']}\" into \"{$res['target_label']}\" ({$res['moved_products']} product link(s) updated).",
                "「{$res['source_label']}」を「{$res['target_label']}」へ統合しました（{$res['moved_products']}件の商品紐付けを更新）。"
            ));
        } else {
            setFlash('danger', $res['error'] ?? adminT('Failed to merge tags.', 'タグの統合に失敗しました。'));
        }
        header('Location: tags.php');
        exit;
    }

    if ($action === 'assign_product') {
        $tagId = (int)($_POST['tag_id'] ?? 0);
        $productId = (int)($_POST['product_id'] ?? 0);
        $res = assignTagToProduct($pdo, $tagId, $productId);

        if ($res['success']) {
            $msg = !empty($res['added'])
                ? adminT(
                    "Assigned tag \"{$res['tag_label']}\" to \"{$res['product_name']}\".",
                    "商品「{$res['product_name']}」にタグ「{$res['tag_label']}」を割り当てました。"
                )
                : adminT(
                    "\"{$res['product_name']}\" already has tag \"{$res['tag_label']}\".",
                    "商品「{$res['product_name']}」にはすでにタグ「{$res['tag_label']}」が付与されています。"
                );
            setFlash('success', $msg);
        } else {
            setFlash('danger', $res['error'] ?? adminT('Failed to assign tag to product.', '商品へのタグ割り当てに失敗しました。'));
        }
        header('Location: tags.php?view=products&id=' . $tagId);
        exit;
    }

    if ($action === 'remove_product') {
        $tagId = (int)($_POST['tag_id'] ?? 0);
        $productId = (int)($_POST['product_id'] ?? 0);
        $res = removeTagFromProduct($pdo, $tagId, $productId);

        if ($res['success']) {
            setFlash('success', adminT(
                "Removed tag from \"{$res['product_name']}\" (product record kept intact).",
                "商品「{$res['product_name']}」からタグを解除しました（商品自体は保持されます）。"
            ));
        } else {
            setFlash('danger', $res['error'] ?? adminT('Failed to remove tag from product.', 'タグの解除に失敗しました。'));
        }
        header('Location: tags.php?view=products&id=' . $tagId);
        exit;
    }
}

$viewMode = ($_GET['view'] ?? '') === 'products' ? 'products' : 'list';
$viewTagId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : 0;
$viewedTag = ($viewMode === 'products' && $viewTagId > 0) ? getTagWithCountById($pdo, $viewTagId) : null;

if ($viewMode === 'products' && !$viewedTag) {
    setFlash('danger', adminT('The requested tag was not found.', '指定されたタグが見つかりません。'));
    header('Location: tags.php');
    exit;
}

$adminTitle = $viewedTag
    ? adminT('Tagged Products: ' . $viewedTag['name_en'], 'タグ対象商品: ' . (!empty($viewedTag['name_ja']) ? $viewedTag['name_ja'] : $viewedTag['name_en']))
    : adminT('Recommendation Tags', 'おすすめタグ管理');
require_once __DIR__ . '/header.php';

$csrfToken = getCsrfToken();

$catLabelMap = [
    'feeling' => adminT('Feeling (Step 1)', '気分（ステップ1）'),
    'flavor' => adminT('Flavor (Step 2)', 'フレーバー（ステップ2）'),
    'unassigned' => adminT('Unassigned', '未分類'),
];

if ($viewedTag):
    $taggedProducts = getProductsByTagId($pdo, (int)$viewedTag['id']);
    $unassignedProducts = getUnassignedProductsForTag($pdo, (int)$viewedTag['id']);
    $assignedTotal = count($taggedProducts);
    $assignedActive = (int)$viewedTag['active_product_count'];
    $catLabel = $catLabelMap[$viewedTag['category']] ?? ucfirst($viewedTag['category']);
?>

<style>
    .tp-header-bar {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        flex-wrap: wrap;
        gap: 14px;
        margin-bottom: 18px;
        padding-bottom: 16px;
        border-bottom: 1px solid var(--color-border);
    }
    .tp-meta-pills {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-top: 8px;
    }
    .tp-pill {
        display: inline-flex;
        align-items: center;
        padding: 4px 11px;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 600;
        background: #FAF3F2;
        color: var(--color-deep-plum);
        border: 1px solid var(--color-border);
    }
    .tp-pill.on {
        background: #EDF7F0;
        color: #1F6E3D;
        border-color: #C7E6D0;
    }
    .tp-pill.off {
        background: #F4EFEF;
        color: #7D686B;
    }
    .tp-assign-form {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
        align-items: center;
        background: #FAF6F5;
        border: 1px solid var(--color-border);
        border-radius: 10px;
        padding: 14px 16px;
        margin-bottom: 20px;
    }
    .tp-assign-form select {
        flex: 1;
        min-width: 260px;
    }
    .tp-prod-cell {
        display: flex;
        align-items: center;
        gap: 12px;
    }
    .tp-prod-thumb {
        width: 54px;
        height: 54px;
        border-radius: 8px;
        object-fit: cover;
        border: 1px solid var(--color-border);
        flex-shrink: 0;
        background: #FAF5F5;
    }
    .tp-status-badge {
        display: inline-flex;
        align-items: center;
        padding: 4px 10px;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 600;
    }
    .tp-status-badge.active {
        background: #EDF7F0;
        color: #1F6E3D;
    }
    .tp-status-badge.inactive {
        background: #FCEEEF;
        color: #A93B4B;
    }
    .tp-actions-cell {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        align-items: center;
    }
</style>

<div class="admin-card">
    <div class="tp-header-bar">
        <div>
            <div style="margin-bottom:8px;">
                <a href="tags.php" class="btn btn-secondary btn-sm">&larr; <?= e(adminT('Back to All Tags', 'タグ一覧に戻る')); ?></a>
            </div>
            <h2 style="font-size:1.4rem; color:var(--color-deep-plum); margin:0;">
                <?= e(adminT('Tagged Products:', 'タグ対象商品:')); ?> <?= e(formatTagBilingualLabel($viewedTag)); ?>
            </h2>
            <div class="tp-meta-pills">
                <span class="tp-pill"><?= e(adminT('Slug:', 'スラッグ:')); ?> <code style="margin-left:4px;"><?= e($viewedTag['slug']); ?></code></span>
                <span class="tp-pill"><?= e(adminT('Category:', 'カテゴリー:')); ?> <?= e($catLabel); ?></span>
                <span class="tp-pill <?= (int)$viewedTag['is_active'] === 1 ? 'on' : 'off'; ?>">
                    <?= e(adminT('Homepage Display:', 'トップページ表示:')); ?> <?= (int)$viewedTag['is_active'] === 1 ? 'ON' : 'OFF'; ?>
                </span>
                <span class="tp-pill">
                    <?= e(adminT(
                        "{$assignedTotal} assigned ({$assignedActive} active in stock)",
                        "割り当て {$assignedTotal}件（在庫あり {$assignedActive}件）"
                    )); ?>
                </span>
            </div>
        </div>
    </div>

    <!-- Assign Tag to Another Product -->
    <form method="POST" action="tags.php" class="tp-assign-form">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken); ?>">
        <input type="hidden" name="action" value="assign_product">
        <input type="hidden" name="tag_id" value="<?= (int)$viewedTag['id']; ?>">
        <label for="assign-product-select" style="font-size:0.86rem; font-weight:600; color:var(--color-deep-plum); white-space:nowrap;">
            <?= e(adminT('Assign Tag to Product:', '商品にタグを割り当て:')); ?>
        </label>
        <?php if (!empty($unassignedProducts)): ?>
            <select name="product_id" id="assign-product-select" class="form-control" required>
                <option value=""><?= e(adminT('-- Select a product to assign this tag --', '-- タグを割り当てる商品を選択 --')); ?></option>
                <?php foreach ($unassignedProducts as $up):
                    $upActive = ($up['availability'] !== 'sold_out' && (int)$up['stock'] > 0);
                    $upCatName = isAdminJapanese() ? ($up['category_name_ja'] ?? $up['category_name_en'] ?? '未分類') : ($up['category_name_en'] ?? 'Uncategorized');
                ?>
                    <option value="<?= (int)$up['id']; ?>">
                        [<?= e($upCatName); ?>] <?= e($up['name_en']); ?><?= !empty($up['name_ja']) ? ' / ' . e($up['name_ja']) : ''; ?> (<?= e($upActive ? adminT('Active', '販売中') : adminT('Inactive', '非販売')); ?>)
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-primary btn-sm"><?= e(adminT('+ Assign Tag', '+ タグを割り当て')); ?></button>
        <?php else: ?>
            <span style="font-size:0.86rem; color:var(--color-secondary-text);"><?= e(adminT('All products are already assigned to this tag.', 'すべての商品にこのタグが割り当て済みです。')); ?></span>
        <?php endif; ?>
    </form>

    <?php if (empty($taggedProducts)): ?>
        <div style="text-align:center; padding:40px 20px; color:var(--color-secondary-text);">
            <p style="margin-bottom:8px; font-size:0.95rem;"><?= e(adminT('No products are currently assigned to this tag.', '現在このタグに割り当てられている商品はありません。')); ?></p>
            <p style="font-size:0.84rem;"><?= e(adminT('Use the selector above to assign this tag to a product.', '上のプルダウンから商品を選択してタグを割り当ててください。')); ?></p>
        </div>
    <?php else: ?>
        <div style="overflow-x:auto;">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th style="width:40%;"><?= e(adminT('Product', '商品名')); ?></th>
                        <th style="width:18%;"><?= e(adminT('Category', 'カテゴリー')); ?></th>
                        <th style="width:16%;"><?= e(adminT('Status', '販売状態')); ?></th>
                        <th style="width:26%;"><?= e(adminT('Actions', '操作')); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($taggedProducts as $prod):
                        $prodId = (int)$prod['id'];
                        $isProdActive = ($prod['availability'] !== 'sold_out' && (int)$prod['stock'] > 0);
                        $remTagConfirm = adminT(
                            "Remove tag '{$viewedTag['name_en']}' from '{$prod['name_en']}'?\n\nThe product itself will NOT be deleted.",
                            "商品「" . (!empty($prod['name_ja']) ? $prod['name_ja'] : $prod['name_en']) . "」からタグ「" . (!empty($viewedTag['name_ja']) ? $viewedTag['name_ja'] : $viewedTag['name_en']) . "」を解除しますか？\n\n商品自体は削除されません。"
                        );
                    ?>
                    <tr>
                        <td>
                            <div class="tp-prod-cell">
                                <img src="../uploads/products/<?= e($prod['image']); ?>"
                                     alt="<?= e($prod['name_en']); ?>"
                                     class="tp-prod-thumb"
                                     onerror="this.src='../assets/images/logo_banner.jpg'">
                                <div>
                                    <strong style="color:var(--color-deep-plum); display:block;"><?= e(isAdminJapanese() && !empty($prod['name_ja']) ? $prod['name_ja'] : $prod['name_en']); ?></strong>
                                    <?php if (!empty($prod['name_ja'])): ?>
                                        <span style="font-size:0.82rem; color:#6F595C;"><?= e(isAdminJapanese() ? $prod['name_en'] : $prod['name_ja']); ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td>
                            <div style="font-weight:500; color:var(--color-deep-plum);">
                                <?= e(isAdminJapanese() ? ($prod['category_name_ja'] ?? $prod['category_name_en'] ?? '未分類') : ($prod['category_name_en'] ?? 'Uncategorized')); ?>
                            </div>
                            <?php if (!empty($prod['category_name_ja']) && !isAdminJapanese()): ?>
                                <div style="font-size:0.78rem; color:#8B777A;"><?= e($prod['category_name_ja']); ?></div>
                            <?php elseif (!empty($prod['category_name_en']) && isAdminJapanese()): ?>
                                <div style="font-size:0.78rem; color:#8B777A;"><?= e($prod['category_name_en']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($isProdActive): ?>
                                <span class="tp-status-badge active">
                                    <?= e(adminT('Active', '販売中')); ?><?= $prod['availability'] === 'limited' ? e(adminT(' (Limited)', '（残りわずか）')) : ''; ?>
                                </span>
                                <div style="font-size:0.75rem; color:#7E6A6D; margin-top:3px;"><?= e(adminT('Stock:', '在庫:')); ?> <?= (int)$prod['stock']; ?></div>
                            <?php else: ?>
                                <span class="tp-status-badge inactive"><?= e(adminT('Inactive (Sold Out)', '非販売（売り切れ）')); ?></span>
                                <div style="font-size:0.75rem; color:#7E6A6D; margin-top:3px;"><?= e(adminT('Stock:', '在庫:')); ?> <?= (int)$prod['stock']; ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="tp-actions-cell">
                                <a href="products.php?action=edit&id=<?= $prodId; ?>" class="btn btn-secondary btn-sm" style="padding:5px 12px; font-size:0.8rem;">
                                    <?= e(adminT('Edit Product', '商品を編集')); ?>
                                </a>
                                <form method="POST" action="tags.php" style="display:inline; margin:0;"
                                      onsubmit="return confirm(<?= e(json_encode($remTagConfirm, JSON_UNESCAPED_UNICODE)); ?>);">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken); ?>">
                                    <input type="hidden" name="action" value="remove_product">
                                    <input type="hidden" name="tag_id" value="<?= (int)$viewedTag['id']; ?>">
                                    <input type="hidden" name="product_id" value="<?= $prodId; ?>">
                                    <button type="submit" class="btn btn-sm" style="padding:5px 12px; font-size:0.8rem; background:#FFF0F1; color:#A93B4B; border:1px solid #E9C6CA;">
                                        <?= e(adminT('Remove Tag', 'タグを解除')); ?>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php
    require_once __DIR__ . '/footer.php';
    exit;
endif;

$allTags = getAllTagsWithCounts($pdo);
$totalCount = count($allTags);
$activeFeelingCount = 0;
$activeFlavorCount = 0;
$unassignedCount = 0;

foreach ($allTags as $t) {
    if ($t['category'] === 'unassigned') {
        $unassignedCount++;
    } elseif ((int)$t['is_active'] === 1 && (int)$t['active_product_count'] > 0) {
        if ($t['category'] === 'feeling') {
            $activeFeelingCount++;
        } elseif ($t['category'] === 'flavor') {
            $activeFlavorCount++;
        }
    }
}
?>

<style>
    .tag-stats-grid {
        display: grid;
        grid-template-columns: repeat(4, 1fr);
        gap: 16px;
        margin-bottom: 24px;
    }
    .tag-stat-card {
        background: #FFFFFF;
        border: 1px solid var(--color-border);
        border-radius: var(--radius-md);
        padding: 18px 20px;
        box-shadow: var(--shadow-sm);
    }
    .tag-stat-num {
        font-size: 1.75rem;
        font-weight: 700;
        color: var(--color-deep-plum);
        line-height: 1.2;
        margin-top: 4px;
    }
    .tag-stat-lbl {
        font-size: 0.78rem;
        color: var(--color-secondary-text);
        text-transform: uppercase;
        letter-spacing: 0.8px;
        font-weight: 600;
    }
    .tag-toolbar {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 18px;
    }
    .tag-filter-tabs {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }
    .tag-filter-btn {
        border: 1.5px solid var(--color-border);
        background: #FAF7F6;
        color: var(--color-deep-plum);
        padding: 7px 14px;
        border-radius: 999px;
        font-size: 0.84rem;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.15s ease;
    }
    .tag-filter-btn.active,
    .tag-filter-btn:hover {
        background: var(--color-accent-rose, #C87B87);
        border-color: var(--color-accent-rose, #C87B87);
        color: #FFFFFF;
    }
    .tag-search-input {
        padding: 8px 14px;
        border: 1.5px solid var(--color-border);
        border-radius: 999px;
        font-size: 0.88rem;
        min-width: 240px;
        background: #FFFDFC;
    }
    .tag-cat-select {
        padding: 6px 10px;
        border: 1.5px solid var(--color-border);
        border-radius: 8px;
        font-size: 0.85rem;
        background: #FFFFFF;
        color: var(--color-deep-plum);
        font-weight: 500;
    }
    .tag-count-badge {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 4px 10px;
        border-radius: 999px;
        font-size: 0.8rem;
        font-weight: 600;
    }
    .tag-count-badge.has-stock {
        background: #EDF7F0;
        color: #1F6E3D;
    }
    .tag-count-badge.no-stock {
        background: #F4EFEF;
        color: #8B777A;
    }
    /* Accessible Pastel Rose Toggle Switch */
    .sc-switch {
        position: relative;
        display: inline-block;
        width: 48px;
        height: 26px;
        vertical-align: middle;
    }
    .sc-switch input {
        opacity: 0;
        width: 0;
        height: 0;
    }
    .sc-slider {
        position: absolute;
        cursor: pointer;
        inset: 0;
        background-color: #DCD0D2;
        transition: 0.2s;
        border-radius: 999px;
    }
    .sc-slider:before {
        position: absolute;
        content: "";
        height: 20px;
        width: 20px;
        left: 3px;
        bottom: 3px;
        background-color: #FFFFFF;
        transition: 0.2s;
        border-radius: 50%;
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.18);
    }
    .sc-switch input:checked + .sc-slider {
        background-color: #C87B87;
    }
    .sc-switch input:checked + .sc-slider:before {
        transform: translateX(22px);
    }
    .sc-switch input:disabled + .sc-slider {
        background-color: #EBE4E5;
        cursor: not-allowed;
        opacity: 0.65;
    }
    .tag-guardrail-hint {
        display: block;
        font-size: 0.74rem;
        color: #9A7D82;
        margin-top: 4px;
    }
    .tag-tools-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 20px;
        margin-bottom: 24px;
    }
    .tag-toast {
        position: fixed;
        bottom: 24px;
        right: 24px;
        background: #2D2224;
        color: #FFFFFF;
        padding: 12px 18px;
        border-radius: 10px;
        font-size: 0.88rem;
        box-shadow: 0 8px 24px rgba(0,0,0,0.18);
        z-index: 9999;
        opacity: 0;
        transform: translateY(10px);
        transition: all 0.2s ease;
        pointer-events: none;
    }
    .tag-toast.show {
        opacity: 1;
        transform: translateY(0);
    }
    .tag-toast.error {
        background: #A93B4B;
    }
    @media (max-width: 900px) {
        .tag-stats-grid { grid-template-columns: 1fr 1fr; }
        .tag-tools-grid { grid-template-columns: 1fr; }
    }
</style>

<div class="tag-stats-grid">
    <div class="tag-stat-card">
        <div class="tag-stat-lbl"><?= e(adminT('Total Tags', '総タグ数')); ?></div>
        <div class="tag-stat-num"><?= $totalCount; ?></div>
    </div>
    <div class="tag-stat-card">
        <div class="tag-stat-lbl"><?= e(adminT('Live Step 1 (Feeling)', '公開中 ステップ1（気分）')); ?></div>
        <div class="tag-stat-num" id="stat-active-feeling"><?= $activeFeelingCount; ?></div>
    </div>
    <div class="tag-stat-card">
        <div class="tag-stat-lbl"><?= e(adminT('Live Step 2 (Flavor)', '公開中 ステップ2（フレーバー）')); ?></div>
        <div class="tag-stat-num" id="stat-active-flavor"><?= $activeFlavorCount; ?></div>
    </div>
    <div class="tag-stat-card">
        <div class="tag-stat-lbl"><?= e(adminT('Unassigned', '未分類')); ?></div>
        <div class="tag-stat-num" id="stat-unassigned"><?= $unassignedCount; ?></div>
    </div>
</div>

<div class="tag-tools-grid">
    <!-- Add New Tag Card -->
    <div class="admin-card" style="margin-bottom:0;">
        <h3 style="font-size:1.05rem; margin-bottom:6px; color:var(--color-deep-plum);"><?= e(adminT('+ Add New Tag', '+ 新しいタグを追加')); ?></h3>
        <p style="font-size:0.82rem; color:var(--color-secondary-text); margin-bottom:14px;">
            <?php if (isAdminJapanese()): ?>
                新しいタグは初期設定で <strong>OFF</strong>（非表示）になり、在庫のある商品を1件以上割り当ててから公開できます。
            <?php else: ?>
                New tags start <strong>OFF</strong> by default until assigned to at least one in-stock dessert.
            <?php endif; ?>
        </p>
        <form method="POST" action="tags.php" style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken); ?>">
            <input type="hidden" name="action" value="create_tag">
            <div>
                <label class="form-label" style="font-size:0.8rem;"><?= e(adminT('English Name', '英語名')); ?> *</label>
                <input type="text" name="name_en" class="form-control" required placeholder="<?= e(adminT('e.g. Matcha', '例: Matcha')); ?>">
            </div>
            <div>
                <label class="form-label" style="font-size:0.8rem;"><?= e(adminT('Japanese Name (日本語)', '日本語名')); ?></label>
                <input type="text" name="name_ja" class="form-control" placeholder="<?= e(adminT('e.g. 抹茶', '例: 抹茶')); ?>">
            </div>
            <div>
                <label class="form-label" style="font-size:0.8rem;"><?= e(adminT('Category', 'カテゴリー')); ?></label>
                <select name="category" class="form-control">
                    <option value="flavor"><?= e(adminT('Flavor (Step 2)', 'フレーバー（ステップ2）')); ?></option>
                    <option value="feeling"><?= e(adminT('Feeling (Step 1)', '気分（ステップ1）')); ?></option>
                    <option value="unassigned"><?= e(adminT('Unassigned', '未分類')); ?></option>
                </select>
            </div>
            <div style="display:flex; align-items:flex-end;">
                <button type="submit" class="btn btn-primary" style="width:100%;"><?= e(adminT('Create Tag', 'タグを作成')); ?></button>
            </div>
        </form>
    </div>

    <!-- Merge Duplicate Tags Card -->
    <div class="admin-card" style="margin-bottom:0;">
        <h3 style="font-size:1.05rem; margin-bottom:6px; color:var(--color-deep-plum);"><?= e(adminT('Merge Duplicate Tags', '重複タグを統合')); ?></h3>
        <p style="font-size:0.82rem; color:var(--color-secondary-text); margin-bottom:14px;">
            <?= e(adminT(
                'Move all products from a duplicate/typo tag into a canonical tag, then remove the duplicate.',
                '重複・表記揺れタグに紐づくすべての商品を正規タグへ移行し、重複タグを削除します。'
            )); ?>
        </p>
        <form method="POST" action="tags.php" onsubmit="return confirmMergeTags(this);" style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken); ?>">
            <input type="hidden" name="action" value="merge_tags">
            <div>
                <label class="form-label" style="font-size:0.8rem;"><?= e(adminT('Source Tag (Will Be Removed)', '統合元タグ（削除されます）')); ?></label>
                <select name="source_tag_id" class="form-control" required>
                    <option value=""><?= e(adminT('-- Select duplicate tag --', '-- 重複タグを選択 --')); ?></option>
                    <?php foreach ($allTags as $t): ?>
                        <option value="<?= (int)$t['id']; ?>">
                            <?= e(formatTagBilingualLabel($t)); ?> (<?= e($t['slug']); ?> · <?= (int)$t['total_product_count']; ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" style="font-size:0.8rem;"><?= e(adminT('Target Canonical Tag (Keep)', '統合先タグ（残すタグ）')); ?></label>
                <select name="target_tag_id" class="form-control" required>
                    <option value=""><?= e(adminT('-- Select target tag --', '-- 統合先タグを選択 --')); ?></option>
                    <?php foreach ($allTags as $t): ?>
                        <option value="<?= (int)$t['id']; ?>">
                            <?= e(formatTagBilingualLabel($t)); ?> [<?= e($catLabelMap[$t['category']] ?? ucfirst($t['category'])); ?>]
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="grid-column: 1 / -1; display:flex; justify-content:flex-end;">
                <button type="submit" class="btn btn-secondary"><?= e(adminT('Merge Tag & Update Products', 'タグを統合して商品を更新')); ?></button>
            </div>
        </form>
    </div>
</div>

<!-- Master Tag Table -->
<div class="admin-card">
    <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; margin-bottom:16px;">
        <div>
            <h2 style="font-size:1.35rem; color:var(--color-deep-plum);"><?= e(adminT('Recommendation Tag Management', 'おすすめタグ管理')); ?></h2>
            <p style="font-size:0.85rem; color:var(--color-secondary-text);">
                <?= e(adminT(
                    'Control which bilingual tags appear in Step 1 (Feeling) and Step 2 (Flavor) of the homepage dessert finder. Hidden tags stay linked to their products.',
                    'トップページのスイーツ診断（ステップ1：気分 / ステップ2：フレーバー）に表示するタグを管理します。非表示にしても商品との紐付けは維持されます。'
                )); ?>
            </p>
        </div>
    </div>

    <div class="tag-toolbar">
        <div class="tag-filter-tabs">
            <button type="button" class="tag-filter-btn active" data-filter="all"><?= e(adminT('All', 'すべて')); ?> (<?= $totalCount; ?>)</button>
            <button type="button" class="tag-filter-btn" data-filter="feeling"><?= e(adminT('Feeling (Step 1)', '気分（ステップ1）')); ?></button>
            <button type="button" class="tag-filter-btn" data-filter="flavor"><?= e(adminT('Flavor (Step 2)', 'フレーバー（ステップ2）')); ?></button>
            <button type="button" class="tag-filter-btn" data-filter="unassigned"><?= e(adminT('Unassigned', '未分類')); ?> (<?= $unassignedCount; ?>)</button>
        </div>
        <input type="search" id="tag-search" class="tag-search-input" placeholder="<?= e(adminT('Search English, 日本語, or slug...', '英語・日本語・スラッグで検索...')); ?>">
    </div>

    <div style="overflow-x:auto;">
        <table class="admin-table" id="tags-table">
            <thead>
                <tr>
                    <th style="width:30%;"><?= e(adminT('Tag Name (EN / 日本語)', 'タグ名（英語 / 日本語）')); ?></th>
                    <th style="width:17%;"><?= e(adminT('Category', 'カテゴリー')); ?></th>
                    <th style="width:17%;"><?= e(adminT('Assigned Products', '対象商品数')); ?></th>
                    <th style="width:16%;"><?= e(adminT('Homepage Display', 'トップページ表示')); ?></th>
                    <th style="width:20%;"><?= e(adminT('Actions', '操作')); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($allTags as $tag):
                    $activeCount = (int)$tag['active_product_count'];
                    $totalProdCount = (int)$tag['total_product_count'];
                    $isActive = (int)$tag['is_active'] === 1;
                    $canEnable = ($tag['category'] !== 'unassigned' && $activeCount > 0);
                    $guardrailReason = '';
                    if ($tag['category'] === 'unassigned') {
                        $guardrailReason = adminT('Assign Feeling or Flavor first', '先に「気分」または「フレーバー」を設定してください');
                    } elseif ($activeCount === 0) {
                        $guardrailReason = adminT('Needs ≥1 in-stock product', '在庫あり商品が1件以上必要です');
                    }
                    $searchBlob = mb_strtolower($tag['name_en'] . ' ' . ($tag['name_ja'] ?? '') . ' ' . $tag['slug'], 'UTF-8');
                ?>
                <tr class="tag-row"
                    data-tag-id="<?= (int)$tag['id']; ?>"
                    data-category="<?= e($tag['category']); ?>"
                    data-active-count="<?= $activeCount; ?>"
                    data-search="<?= e($searchBlob); ?>">
                    <td>
                        <div class="tag-name-display">
                            <strong style="color:var(--color-deep-plum);"><?= e($tag['name_en']); ?></strong>
                            <?php if (!empty($tag['name_ja'])): ?>
                                <span style="color:#6F595C;"> / <?= e($tag['name_ja']); ?></span>
                            <?php else: ?>
                                <span style="color:#B09A9D; font-size:0.8rem;"> / <?= e(adminT('(no JA)', '（日本語未設定）')); ?></span>
                            <?php endif; ?>
                        </div>
                        <div style="font-size:0.75rem; color:#9C878A; font-family:monospace; margin-top:2px;">
                            <?= e($tag['slug']); ?>
                        </div>
                    </td>
                    <td>
                        <select class="tag-cat-select" data-tag-id="<?= (int)$tag['id']; ?>">
                            <option value="feeling" <?= $tag['category'] === 'feeling' ? 'selected' : ''; ?>><?= e(adminT('Feeling (Step 1)', '気分（ステップ1）')); ?></option>
                            <option value="flavor" <?= $tag['category'] === 'flavor' ? 'selected' : ''; ?>><?= e(adminT('Flavor (Step 2)', 'フレーバー（ステップ2）')); ?></option>
                            <option value="unassigned" <?= $tag['category'] === 'unassigned' ? 'selected' : ''; ?>><?= e(adminT('Unassigned', '未分類')); ?></option>
                        </select>
                    </td>
                    <td>
                        <span class="tag-count-badge <?= $totalProdCount > 0 ? 'has-stock' : 'no-stock'; ?>">
                            <?= e(adminT($totalProdCount . ' ' . ($totalProdCount === 1 ? 'product' : 'products'), $totalProdCount . '件')); ?>
                        </span>
                        <div style="font-size:0.74rem; color:#8B777A; margin-top:3px;">
                            <?= e(adminT($activeCount . ' active in stock', '在庫あり ' . $activeCount . '件')); ?>
                        </div>
                    </td>
                    <td>
                        <label class="sc-switch" title="<?= e($guardrailReason ?: adminT('Toggle homepage visibility', 'トップページ表示を切り替え')); ?>">
                            <input type="checkbox"
                                   class="tag-active-toggle"
                                   data-tag-id="<?= (int)$tag['id']; ?>"
                                   <?= $isActive ? 'checked' : ''; ?>
                                   <?= (!$canEnable && !$isActive) ? 'disabled' : ''; ?>>
                            <span class="sc-slider"></span>
                        </label>
                        <span class="tag-status-text" style="margin-left:8px; font-size:0.82rem; font-weight:600; color:<?= $isActive ? '#C87B87' : '#8B777A'; ?>;">
                            <?= $isActive ? 'ON' : 'OFF'; ?>
                        </span>
                        <span class="tag-guardrail-hint"><?= e($guardrailReason); ?></span>
                    </td>
                    <td>
                        <div style="display:flex; flex-wrap:wrap; gap:6px; align-items:center;">
                            <a href="tags.php?view=products&id=<?= (int)$tag['id']; ?>"
                               class="btn btn-primary btn-sm"
                               style="padding:4px 10px; font-size:0.78rem; white-space:nowrap;">
                                <?= e(adminT('View Tagged Products', '対象商品を見る')); ?>
                            </a>
                            <button type="button"
                                    class="btn btn-secondary btn-sm tag-edit-btn"
                                    data-tag-id="<?= (int)$tag['id']; ?>"
                                    data-name-en="<?= e($tag['name_en']); ?>"
                                    data-name-ja="<?= e($tag['name_ja'] ?? ''); ?>"
                                    style="padding:4px 10px; font-size:0.78rem;">
                                <?= e(adminT('Edit', '編集')); ?>
                            </button>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Inline Edit Tag Name Modal -->
<div id="edit-tag-modal" style="display:none; position:fixed; inset:0; background:rgba(45,34,36,0.45); z-index:9998; align-items:center; justify-content:center; padding:16px;">
    <div style="background:#FFFFFF; border-radius:14px; max-width:440px; width:100%; padding:24px; box-shadow:0 16px 40px rgba(0,0,0,0.2);">
        <h3 style="margin-bottom:14px; color:var(--color-deep-plum);"><?= e(adminT('Edit Tag Labels', 'タグラベルを編集')); ?></h3>
        <form method="POST" action="tags.php">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken); ?>">
            <input type="hidden" name="action" value="update_names">
            <input type="hidden" name="tag_id" id="edit-tag-id">
            <div class="form-group">
                <label class="form-label"><?= e(adminT('English Name', '英語名')); ?> *</label>
                <input type="text" name="name_en" id="edit-tag-en" class="form-control" required>
            </div>
            <div class="form-group">
                <label class="form-label"><?= e(adminT('Japanese Name (日本語)', '日本語名')); ?></label>
                <input type="text" name="name_ja" id="edit-tag-ja" class="form-control" placeholder="<?= e(adminT('e.g. チョコレート', '例: チョコレート')); ?>">
            </div>
            <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:18px;">
                <button type="button" class="btn btn-secondary" onclick="closeEditTagModal()"><?= e(adminT('Cancel', 'キャンセル')); ?></button>
                <button type="submit" class="btn btn-primary"><?= e(adminT('Save Labels', 'ラベルを保存')); ?></button>
            </div>
        </form>
    </div>
</div>

<div id="tag-toast" class="tag-toast"></div>

<script>
const TAG_CSRF = <?= json_encode($csrfToken); ?>;
const TAG_I18N = <?= json_encode([
    'sameTags' => adminT('Source and Target tags must be different.', '統合元と統合先には異なるタグを選択してください。'),
    'confirmMerge' => adminT(
        "Merge \"{src}\" INTO \"{dst}\"?\n\nAll linked products will be updated and the source tag will be permanently deleted.",
        "「{src}」を「{dst}」に統合しますか？\n\n紐づく商品はすべて移行され、統合元タグは完全に削除されます。"
    ),
    'assignFirst' => adminT('Assign Feeling or Flavor first', '先に「気分」または「フレーバー」を設定してください'),
    'needsStock' => adminT('Needs ≥1 in-stock product', '在庫あり商品が1件以上必要です'),
    'toggleTitle' => adminT('Toggle homepage visibility', 'トップページ表示を切り替え'),
    'movedUnassigned' => adminT('Moved to Unassigned (automatically turned OFF).', '未分類へ移動しました（自動的にOFFになりました）。'),
    'catUpdated' => adminT('Category updated.', 'カテゴリーを更新しました。'),
    'catFailed' => adminT('Could not update category.', 'カテゴリーを更新できませんでした。'),
    'catNetErr' => adminT('Network error updating category.', 'カテゴリーの更新中に通信エラーが発生しました。'),
    'tagEnabled' => adminT('Tag enabled on homepage.', 'タグをトップページに表示（ON）にしました。'),
    'tagHidden' => adminT('Tag hidden from homepage.', 'タグをトップページから非表示（OFF）にしました。'),
    'visFailed' => adminT('Cannot update visibility.', '表示設定を更新できませんでした。'),
    'visNetErr' => adminT('Network error updating visibility.', '表示設定の更新中に通信エラーが発生しました。'),
], JSON_UNESCAPED_UNICODE); ?>;

function showTagToast(message, isError = false) {
    const toast = document.getElementById('tag-toast');
    toast.textContent = message;
    toast.classList.toggle('error', isError);
    toast.classList.add('show');
    clearTimeout(window._tagToastTimer);
    window._tagToastTimer = setTimeout(() => toast.classList.remove('show'), 2800);
}

function confirmMergeTags(form) {
    const src = form.source_tag_id;
    const dst = form.target_tag_id;
    if (!src.value || !dst.value) return false;
    if (src.value === dst.value) {
        alert(TAG_I18N.sameTags);
        return false;
    }
    const srcText = src.options[src.selectedIndex].text;
    const dstText = dst.options[dst.selectedIndex].text;
    return confirm(TAG_I18N.confirmMerge.replace('{src}', srcText).replace('{dst}', dstText));
}

function updateRowGuardrail(row, category, activeCount, isActive) {
    const toggle = row.querySelector('.tag-active-toggle');
    const statusText = row.querySelector('.tag-status-text');
    const hint = row.querySelector('.tag-guardrail-hint');
    const switchLabel = row.querySelector('.sc-switch');

    const canEnable = (category !== 'unassigned' && activeCount > 0);
    let reason = '';
    if (category === 'unassigned') {
        reason = TAG_I18N.assignFirst;
    } else if (activeCount === 0) {
        reason = TAG_I18N.needsStock;
    }

    row.dataset.category = category;
    toggle.checked = !!isActive;
    toggle.disabled = (!canEnable && !isActive);
    statusText.textContent = isActive ? 'ON' : 'OFF';
    statusText.style.color = isActive ? '#C87B87' : '#8B777A';
    hint.textContent = reason;
    switchLabel.title = reason || TAG_I18N.toggleTitle;
}

// Category dropdown AJAX update
document.querySelectorAll('.tag-cat-select').forEach(select => {
    select.addEventListener('change', async () => {
        const tagId = select.dataset.tagId;
        const category = select.value;
        const row = select.closest('.tag-row');

        const body = new URLSearchParams({
            csrf_token: TAG_CSRF,
            ajax: '1',
            action: 'update_category',
            tag_id: tagId,
            category: category
        });

        try {
            const res = await fetch('tags.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body
            });
            const data = await res.json();
            if (data.success && data.tag) {
                updateRowGuardrail(row, data.tag.category, parseInt(data.tag.active_product_count, 10), parseInt(data.tag.is_active, 10) === 1);
                showTagToast(data.auto_deactivated ? TAG_I18N.movedUnassigned : TAG_I18N.catUpdated);
            } else {
                showTagToast(data.error || TAG_I18N.catFailed, true);
            }
        } catch (err) {
            showTagToast(TAG_I18N.catNetErr, true);
        }
    });
});

// Visibility toggle AJAX update
document.querySelectorAll('.tag-active-toggle').forEach(toggle => {
    toggle.addEventListener('change', async () => {
        const tagId = toggle.dataset.tagId;
        const desired = toggle.checked;
        const row = toggle.closest('.tag-row');

        const body = new URLSearchParams({
            csrf_token: TAG_CSRF,
            ajax: '1',
            action: 'toggle_visibility',
            tag_id: tagId,
            is_active: desired ? '1' : '0'
        });

        try {
            const res = await fetch('tags.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body
            });
            const data = await res.json();
            if (data.success && data.tag) {
                updateRowGuardrail(row, data.tag.category, parseInt(data.tag.active_product_count, 10), parseInt(data.tag.is_active, 10) === 1);
                showTagToast(desired ? TAG_I18N.tagEnabled : TAG_I18N.tagHidden);
            } else {
                toggle.checked = !desired;
                showTagToast(data.error || TAG_I18N.visFailed, true);
            }
        } catch (err) {
            toggle.checked = !desired;
            showTagToast(TAG_I18N.visNetErr, true);
        }
    });
});

// Filter tabs & search
let activeFilter = 'all';
function applyTagFilters() {
    const q = (document.getElementById('tag-search').value || '').trim().toLowerCase();
    document.querySelectorAll('.tag-row').forEach(row => {
        const matchesCat = (activeFilter === 'all' || row.dataset.category === activeFilter);
        const matchesSearch = (q === '' || (row.dataset.search || '').includes(q));
        row.style.display = (matchesCat && matchesSearch) ? '' : 'none';
    });
}
document.querySelectorAll('.tag-filter-btn').forEach(btn => {
    btn.addEventListener('click', () => {
        document.querySelectorAll('.tag-filter-btn').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
        activeFilter = btn.dataset.filter;
        applyTagFilters();
    });
});
document.getElementById('tag-search').addEventListener('input', applyTagFilters);

// Edit label modal
document.querySelectorAll('.tag-edit-btn').forEach(btn => {
    btn.addEventListener('click', () => {
        document.getElementById('edit-tag-id').value = btn.dataset.tagId;
        document.getElementById('edit-tag-en').value = btn.dataset.nameEn;
        document.getElementById('edit-tag-ja').value = btn.dataset.nameJa;
        document.getElementById('edit-tag-modal').style.display = 'flex';
    });
});
function closeEditTagModal() {
    document.getElementById('edit-tag-modal').style.display = 'none';
}
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
