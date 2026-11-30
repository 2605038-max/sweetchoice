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
            echo json_encode(['success' => false, 'error' => 'Invalid CSRF token. Please refresh the page.']);
            exit;
        }
        setFlash('danger', 'Invalid CSRF token. Please try again.');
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
        setFlash($res['success'] ? 'success' : 'danger', $res['success'] ? 'Tag visibility updated.' : ($res['error'] ?? 'Failed to update visibility.'));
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
        setFlash($res['success'] ? 'success' : 'danger', $res['success'] ? 'Tag category updated.' : ($res['error'] ?? 'Failed to update category.'));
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
        setFlash($res['success'] ? 'success' : 'danger', $res['success'] ? 'Tag label updated.' : ($res['error'] ?? 'Failed to update label.'));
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
            $msg = !empty($res['existed'])
                ? 'Tag already existed and was reused: ' . formatTagBilingualLabel($res['tag'])
                : 'New tag created (inactive by default): ' . formatTagBilingualLabel($res['tag']);
            setFlash('success', $msg);
        } else {
            setFlash('danger', $res['error'] ?? 'Failed to create tag.');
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
            setFlash('success', "Merged \"{$res['source_label']}\" into \"{$res['target_label']}\" ({$res['moved_products']} product link(s) updated).");
        } else {
            setFlash('danger', $res['error'] ?? 'Failed to merge tags.');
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
                ? "Assigned tag \"{$res['tag_label']}\" to \"{$res['product_name']}\"."
                : "\"{$res['product_name']}\" already has tag \"{$res['tag_label']}\".";
            setFlash('success', $msg);
        } else {
            setFlash('danger', $res['error'] ?? 'Failed to assign tag to product.');
        }
        header('Location: tags.php?view=products&id=' . $tagId);
        exit;
    }

    if ($action === 'remove_product') {
        $tagId = (int)($_POST['tag_id'] ?? 0);
        $productId = (int)($_POST['product_id'] ?? 0);
        $res = removeTagFromProduct($pdo, $tagId, $productId);

        if ($res['success']) {
            setFlash('success', "Removed tag from \"{$res['product_name']}\" (product record kept intact).");
        } else {
            setFlash('danger', $res['error'] ?? 'Failed to remove tag from product.');
        }
        header('Location: tags.php?view=products&id=' . $tagId);
        exit;
    }
}

$viewMode = ($_GET['view'] ?? '') === 'products' ? 'products' : 'list';
$viewTagId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : 0;
$viewedTag = ($viewMode === 'products' && $viewTagId > 0) ? getTagWithCountById($pdo, $viewTagId) : null;

if ($viewMode === 'products' && !$viewedTag) {
    setFlash('danger', 'The requested tag was not found.');
    header('Location: tags.php');
    exit;
}

$adminTitle = $viewedTag
    ? ('Tagged Products: ' . $viewedTag['name_en'])
    : 'Recommendation Tags';
require_once __DIR__ . '/header.php';

$csrfToken = getCsrfToken();

if ($viewedTag):
    $taggedProducts = getProductsByTagId($pdo, (int)$viewedTag['id']);
    $unassignedProducts = getUnassignedProductsForTag($pdo, (int)$viewedTag['id']);
    $assignedTotal = count($taggedProducts);
    $assignedActive = (int)$viewedTag['active_product_count'];
    $catLabelMap = [
        'feeling' => 'Feeling (Step 1)',
        'flavor' => 'Flavor (Step 2)',
        'unassigned' => 'Unassigned',
    ];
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
                <a href="tags.php" class="btn btn-secondary btn-sm">&larr; Back to All Tags</a>
            </div>
            <h2 style="font-size:1.4rem; color:var(--color-deep-plum); margin:0;">
                Tagged Products: <?= e(formatTagBilingualLabel($viewedTag)); ?>
            </h2>
            <div class="tp-meta-pills">
                <span class="tp-pill">Slug: <code style="margin-left:4px;"><?= e($viewedTag['slug']); ?></code></span>
                <span class="tp-pill">Category: <?= e($catLabel); ?></span>
                <span class="tp-pill <?= (int)$viewedTag['is_active'] === 1 ? 'on' : 'off'; ?>">
                    Homepage Display: <?= (int)$viewedTag['is_active'] === 1 ? 'ON' : 'OFF'; ?>
                </span>
                <span class="tp-pill">
                    <?= $assignedTotal; ?> assigned (<?= $assignedActive; ?> active in stock)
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
            Assign Tag to Product:
        </label>
        <?php if (!empty($unassignedProducts)): ?>
            <select name="product_id" id="assign-product-select" class="form-control" required>
                <option value="">-- Select a product to assign this tag --</option>
                <?php foreach ($unassignedProducts as $up):
                    $upActive = ($up['availability'] !== 'sold_out' && (int)$up['stock'] > 0);
                ?>
                    <option value="<?= (int)$up['id']; ?>">
                        [<?= e($up['category_name_en'] ?? 'Uncategorized'); ?>] <?= e($up['name_en']); ?><?= !empty($up['name_ja']) ? ' / ' . e($up['name_ja']) : ''; ?> (<?= $upActive ? 'Active' : 'Inactive'; ?>)
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-primary btn-sm">+ Assign Tag</button>
        <?php else: ?>
            <span style="font-size:0.86rem; color:var(--color-secondary-text);">All products are already assigned to this tag.</span>
        <?php endif; ?>
    </form>

    <?php if (empty($taggedProducts)): ?>
        <div style="text-align:center; padding:40px 20px; color:var(--color-secondary-text);">
            <p style="margin-bottom:8px; font-size:0.95rem;">No products are currently assigned to this tag.</p>
            <p style="font-size:0.84rem;">Use the selector above to assign this tag to a product.</p>
        </div>
    <?php else: ?>
        <div style="overflow-x:auto;">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th style="width:40%;">Product</th>
                        <th style="width:18%;">Category</th>
                        <th style="width:16%;">Status</th>
                        <th style="width:26%;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($taggedProducts as $prod):
                        $prodId = (int)$prod['id'];
                        $isProdActive = ($prod['availability'] !== 'sold_out' && (int)$prod['stock'] > 0);
                    ?>
                    <tr>
                        <td>
                            <div class="tp-prod-cell">
                                <img src="../uploads/products/<?= e($prod['image']); ?>"
                                     alt="<?= e($prod['name_en']); ?>"
                                     class="tp-prod-thumb"
                                     onerror="this.src='../assets/images/logo_banner.jpg'">
                                <div>
                                    <strong style="color:var(--color-deep-plum); display:block;"><?= e($prod['name_en']); ?></strong>
                                    <?php if (!empty($prod['name_ja'])): ?>
                                        <span style="font-size:0.82rem; color:#6F595C;"><?= e($prod['name_ja']); ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td>
                            <div style="font-weight:500; color:var(--color-deep-plum);"><?= e($prod['category_name_en'] ?? 'Uncategorized'); ?></div>
                            <?php if (!empty($prod['category_name_ja'])): ?>
                                <div style="font-size:0.78rem; color:#8B777A;"><?= e($prod['category_name_ja']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($isProdActive): ?>
                                <span class="tp-status-badge active">
                                    Active<?= $prod['availability'] === 'limited' ? ' (Limited)' : ''; ?>
                                </span>
                                <div style="font-size:0.75rem; color:#7E6A6D; margin-top:3px;">Stock: <?= (int)$prod['stock']; ?></div>
                            <?php else: ?>
                                <span class="tp-status-badge inactive">Inactive (Sold Out)</span>
                                <div style="font-size:0.75rem; color:#7E6A6D; margin-top:3px;">Stock: <?= (int)$prod['stock']; ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="tp-actions-cell">
                                <a href="products.php?action=edit&id=<?= $prodId; ?>" class="btn btn-secondary btn-sm" style="padding:5px 12px; font-size:0.8rem;">
                                    Edit Product
                                </a>
                                <form method="POST" action="tags.php" style="display:inline; margin:0;"
                                      onsubmit="return confirm('Remove tag \'<?= e(addslashes($viewedTag['name_en'])); ?>\' from \'<?= e(addslashes($prod['name_en'])); ?>\'?\n\nThe product itself will NOT be deleted.');">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken); ?>">
                                    <input type="hidden" name="action" value="remove_product">
                                    <input type="hidden" name="tag_id" value="<?= (int)$viewedTag['id']; ?>">
                                    <input type="hidden" name="product_id" value="<?= $prodId; ?>">
                                    <button type="submit" class="btn btn-sm" style="padding:5px 12px; font-size:0.8rem; background:#FFF0F1; color:#A93B4B; border:1px solid #E9C6CA;">
                                        Remove Tag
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
        <div class="tag-stat-lbl">Total Tags</div>
        <div class="tag-stat-num"><?= $totalCount; ?></div>
    </div>
    <div class="tag-stat-card">
        <div class="tag-stat-lbl">Live Step 1 (Feeling)</div>
        <div class="tag-stat-num" id="stat-active-feeling"><?= $activeFeelingCount; ?></div>
    </div>
    <div class="tag-stat-card">
        <div class="tag-stat-lbl">Live Step 2 (Flavor)</div>
        <div class="tag-stat-num" id="stat-active-flavor"><?= $activeFlavorCount; ?></div>
    </div>
    <div class="tag-stat-card">
        <div class="tag-stat-lbl">Unassigned</div>
        <div class="tag-stat-num" id="stat-unassigned"><?= $unassignedCount; ?></div>
    </div>
</div>

<div class="tag-tools-grid">
    <!-- Add New Tag Card -->
    <div class="admin-card" style="margin-bottom:0;">
        <h3 style="font-size:1.05rem; margin-bottom:6px; color:var(--color-deep-plum);">+ Add New Tag</h3>
        <p style="font-size:0.82rem; color:var(--color-secondary-text); margin-bottom:14px;">
            New tags start <strong>OFF</strong> by default until assigned to at least one in-stock dessert.
        </p>
        <form method="POST" action="tags.php" style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken); ?>">
            <input type="hidden" name="action" value="create_tag">
            <div>
                <label class="form-label" style="font-size:0.8rem;">English Name *</label>
                <input type="text" name="name_en" class="form-control" required placeholder="e.g. Matcha">
            </div>
            <div>
                <label class="form-label" style="font-size:0.8rem;">Japanese Name (日本語)</label>
                <input type="text" name="name_ja" class="form-control" placeholder="e.g. 抹茶">
            </div>
            <div>
                <label class="form-label" style="font-size:0.8rem;">Category</label>
                <select name="category" class="form-control">
                    <option value="flavor">Flavor (Step 2)</option>
                    <option value="feeling">Feeling (Step 1)</option>
                    <option value="unassigned">Unassigned</option>
                </select>
            </div>
            <div style="display:flex; align-items:flex-end;">
                <button type="submit" class="btn btn-primary" style="width:100%;">Create Tag</button>
            </div>
        </form>
    </div>

    <!-- Merge Duplicate Tags Card -->
    <div class="admin-card" style="margin-bottom:0;">
        <h3 style="font-size:1.05rem; margin-bottom:6px; color:var(--color-deep-plum);">Merge Duplicate Tags</h3>
        <p style="font-size:0.82rem; color:var(--color-secondary-text); margin-bottom:14px;">
            Move all products from a duplicate/typo tag into a canonical tag, then remove the duplicate.
        </p>
        <form method="POST" action="tags.php" onsubmit="return confirmMergeTags(this);" style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken); ?>">
            <input type="hidden" name="action" value="merge_tags">
            <div>
                <label class="form-label" style="font-size:0.8rem;">Source Tag (Will Be Removed)</label>
                <select name="source_tag_id" class="form-control" required>
                    <option value="">-- Select duplicate tag --</option>
                    <?php foreach ($allTags as $t): ?>
                        <option value="<?= (int)$t['id']; ?>">
                            <?= e(formatTagBilingualLabel($t)); ?> (<?= e($t['slug']); ?> · <?= (int)$t['total_product_count']; ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" style="font-size:0.8rem;">Target Canonical Tag (Keep)</label>
                <select name="target_tag_id" class="form-control" required>
                    <option value="">-- Select target tag --</option>
                    <?php foreach ($allTags as $t): ?>
                        <option value="<?= (int)$t['id']; ?>">
                            <?= e(formatTagBilingualLabel($t)); ?> [<?= ucfirst($t['category']); ?>]
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="grid-column: 1 / -1; display:flex; justify-content:flex-end;">
                <button type="submit" class="btn btn-secondary">Merge Tag &amp; Update Products</button>
            </div>
        </form>
    </div>
</div>

<!-- Master Tag Table -->
<div class="admin-card">
    <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; margin-bottom:16px;">
        <div>
            <h2 style="font-size:1.35rem; color:var(--color-deep-plum);">Recommendation Tag Management</h2>
            <p style="font-size:0.85rem; color:var(--color-secondary-text);">
                Control which bilingual tags appear in Step 1 (Feeling) and Step 2 (Flavor) of the homepage dessert finder.
                Hidden tags stay linked to their products.
            </p>
        </div>
    </div>

    <div class="tag-toolbar">
        <div class="tag-filter-tabs">
            <button type="button" class="tag-filter-btn active" data-filter="all">All (<?= $totalCount; ?>)</button>
            <button type="button" class="tag-filter-btn" data-filter="feeling">Feeling (Step 1)</button>
            <button type="button" class="tag-filter-btn" data-filter="flavor">Flavor (Step 2)</button>
            <button type="button" class="tag-filter-btn" data-filter="unassigned">Unassigned (<?= $unassignedCount; ?>)</button>
        </div>
        <input type="search" id="tag-search" class="tag-search-input" placeholder="Search English, 日本語, or slug...">
    </div>

    <div style="overflow-x:auto;">
        <table class="admin-table" id="tags-table">
            <thead>
                <tr>
                    <th style="width:30%;">Tag Name (EN / 日本語)</th>
                    <th style="width:17%;">Category</th>
                    <th style="width:17%;">Assigned Products</th>
                    <th style="width:16%;">Homepage Display</th>
                    <th style="width:20%;">Actions</th>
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
                        $guardrailReason = 'Assign Feeling or Flavor first';
                    } elseif ($activeCount === 0) {
                        $guardrailReason = 'Needs ≥1 in-stock product';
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
                                <span style="color:#B09A9D; font-size:0.8rem;"> / (no JA)</span>
                            <?php endif; ?>
                        </div>
                        <div style="font-size:0.75rem; color:#9C878A; font-family:monospace; margin-top:2px;">
                            <?= e($tag['slug']); ?>
                        </div>
                    </td>
                    <td>
                        <select class="tag-cat-select" data-tag-id="<?= (int)$tag['id']; ?>">
                            <option value="feeling" <?= $tag['category'] === 'feeling' ? 'selected' : ''; ?>>Feeling (Step 1)</option>
                            <option value="flavor" <?= $tag['category'] === 'flavor' ? 'selected' : ''; ?>>Flavor (Step 2)</option>
                            <option value="unassigned" <?= $tag['category'] === 'unassigned' ? 'selected' : ''; ?>>Unassigned</option>
                        </select>
                    </td>
                    <td>
                        <span class="tag-count-badge <?= $totalProdCount > 0 ? 'has-stock' : 'no-stock'; ?>">
                            <?= $totalProdCount; ?> <?= $totalProdCount === 1 ? 'product' : 'products'; ?>
                        </span>
                        <div style="font-size:0.74rem; color:#8B777A; margin-top:3px;">
                            <?= $activeCount; ?> active in stock
                        </div>
                    </td>
                    <td>
                        <label class="sc-switch" title="<?= e($guardrailReason ?: 'Toggle homepage visibility'); ?>">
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
                                View Tagged Products
                            </a>
                            <button type="button"
                                    class="btn btn-secondary btn-sm tag-edit-btn"
                                    data-tag-id="<?= (int)$tag['id']; ?>"
                                    data-name-en="<?= e($tag['name_en']); ?>"
                                    data-name-ja="<?= e($tag['name_ja'] ?? ''); ?>"
                                    style="padding:4px 10px; font-size:0.78rem;">
                                Edit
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
        <h3 style="margin-bottom:14px; color:var(--color-deep-plum);">Edit Tag Labels</h3>
        <form method="POST" action="tags.php">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken); ?>">
            <input type="hidden" name="action" value="update_names">
            <input type="hidden" name="tag_id" id="edit-tag-id">
            <div class="form-group">
                <label class="form-label">English Name *</label>
                <input type="text" name="name_en" id="edit-tag-en" class="form-control" required>
            </div>
            <div class="form-group">
                <label class="form-label">Japanese Name (日本語)</label>
                <input type="text" name="name_ja" id="edit-tag-ja" class="form-control" placeholder="例: チョコレート">
            </div>
            <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:18px;">
                <button type="button" class="btn btn-secondary" onclick="closeEditTagModal()">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Labels</button>
            </div>
        </form>
    </div>
</div>

<div id="tag-toast" class="tag-toast"></div>

<script>
const TAG_CSRF = <?= json_encode($csrfToken); ?>;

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
        alert('Source and Target tags must be different.');
        return false;
    }
    const srcText = src.options[src.selectedIndex].text;
    const dstText = dst.options[dst.selectedIndex].text;
    return confirm(`Merge "${srcText}" INTO "${dstText}"?\n\nAll linked products will be updated and the source tag will be permanently deleted.`);
}

function updateRowGuardrail(row, category, activeCount, isActive) {
    const toggle = row.querySelector('.tag-active-toggle');
    const statusText = row.querySelector('.tag-status-text');
    const hint = row.querySelector('.tag-guardrail-hint');
    const switchLabel = row.querySelector('.sc-switch');

    const canEnable = (category !== 'unassigned' && activeCount > 0);
    let reason = '';
    if (category === 'unassigned') {
        reason = 'Assign Feeling or Flavor first';
    } else if (activeCount === 0) {
        reason = 'Needs ≥1 in-stock product';
    }

    row.dataset.category = category;
    toggle.checked = !!isActive;
    toggle.disabled = (!canEnable && !isActive);
    statusText.textContent = isActive ? 'ON' : 'OFF';
    statusText.style.color = isActive ? '#C87B87' : '#8B777A';
    hint.textContent = reason;
    switchLabel.title = reason || 'Toggle homepage visibility';
}

// Category dropdown AJAX update
document.querySelectorAll('.tag-cat-select').forEach(select => {
    select.addEventListener('change', async () => {
        const tagId = select.dataset.tagId;
        const category = select.value;
        const row = select.closest('.tag-row');
        const activeCount = parseInt(row.dataset.activeCount || '0', 10);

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
                showTagToast(data.auto_deactivated ? 'Moved to Unassigned (automatically turned OFF).' : 'Category updated.');
            } else {
                showTagToast(data.error || 'Could not update category.', true);
            }
        } catch (err) {
            showTagToast('Network error updating category.', true);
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
                showTagToast(desired ? 'Tag enabled on homepage.' : 'Tag hidden from homepage.');
            } else {
                toggle.checked = !desired;
                showTagToast(data.error || 'Cannot update visibility.', true);
            }
        } catch (err) {
            toggle.checked = !desired;
            showTagToast('Network error updating visibility.', true);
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
