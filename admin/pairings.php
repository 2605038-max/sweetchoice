<?php
/**
 * Sweet Choice - Product Pairing & Inventory Discounts Administration
 * Allows administrators to manage bidirectional dessert <-> drink pairings,
 * global discount percentage, inventory thresholds, and view live stock eligibility.
 */

require_once __DIR__ . '/lang.php';
$adminTitle = adminT('Product Pairing & Inventory Discounts', 'ペアリング・在庫連動割引管理');
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../includes/pairings.php';

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('danger', adminT('Security token expired. Please refresh and try again.', 'セキュリティトークンの有効期限が切れました。ページを再読み込みして再度お試しください。'));
        header("Location: pairings.php");
        exit;
    }

    $action = $_POST['action'] ?? '';

    // 1. Update Global Settings
    if ($action === 'update_global_settings') {
        $threshold = max(0, (int)($_POST['pairing_inventory_threshold'] ?? 20));
        $percent = max(1, min(100, (int)($_POST['pairing_discount_percent'] ?? 10)));
        $enabled = !empty($_POST['pairing_discount_enabled']) ? '1' : '0';

        $upd = $pdo->prepare("INSERT INTO shop_settings (setting_key, setting_value, description) 
                              VALUES (?, ?, ?) 
                              ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        
        $upd->execute(['pairing_inventory_threshold', (string)$threshold, 'Minimum stock threshold for recommended product to qualify for inventory discount']);
        $upd->execute(['pairing_discount_percent', (string)$percent, 'Default discount percentage for recommended product pairing (inventory-based)']);
        $upd->execute(['pairing_discount_enabled', (string)$enabled, 'Global master switch for pairing discounts (1 = enabled, 0 = disabled)']);

        setFlash('success', adminT('Global inventory discount settings saved successfully.', '在庫連動割引の全体設定を保存しました。'));
        header("Location: pairings.php");
        exit;
    }

    // 2. Add / Pair Products
    if ($action === 'add_pairings') {
        $mainProductId = (int)($_POST['product_id'] ?? 0);
        $pairedIds = $_POST['paired_product_ids'] ?? [];
        $customPctRaw = trim($_POST['custom_discount_percent'] ?? '');
        $customPct = ($customPctRaw !== '' && is_numeric($customPctRaw)) ? max(0, min(100, (int)$customPctRaw)) : null;
        $isActive = !empty($_POST['is_active']) ? 1 : 0;

        if ($mainProductId <= 0 || empty($pairedIds) || !is_array($pairedIds)) {
            setFlash('danger', adminT('Please select a main product and at least one recommended product.', 'メイン商品と1件以上のおすすめペアリング商品を選択してください。'));
            header("Location: pairings.php");
            exit;
        }

        $ins = $pdo->prepare("INSERT INTO product_pairings (product_id, paired_product_id, custom_discount_percent, is_active, sort_order)
                              VALUES (?, ?, ?, ?, ?)
                              ON DUPLICATE KEY UPDATE custom_discount_percent = VALUES(custom_discount_percent), is_active = VALUES(is_active)");

        $count = 0;
        $order = 1;
        foreach ($pairedIds as $pId) {
            $pId = (int)$pId;
            if ($pId > 0 && $pId !== $mainProductId) {
                $ins->execute([$mainProductId, $pId, $customPct, $isActive, $order++]);
                $count++;
            }
        }

        setFlash('success', adminT(
            "Successfully saved {$count} pairing(s) for the selected product.",
            "選択した商品に {$count}件 のペアリングを保存しました。"
        ));
        header("Location: pairings.php?filter_product=" . $mainProductId);
        exit;
    }

    // 3. Edit Single Pairing
    if ($action === 'edit_pairing') {
        $pairingId = (int)($_POST['pairing_id'] ?? 0);
        $customPctRaw = trim($_POST['custom_discount_percent'] ?? '');
        $customPct = ($customPctRaw !== '' && is_numeric($customPctRaw)) ? max(0, min(100, (int)$customPctRaw)) : null;
        $bundleAmtRaw = trim($_POST['bundle_discount_amount'] ?? '');
        $bundleAmt = ($bundleAmtRaw !== '' && is_numeric($bundleAmtRaw)) ? max(0, (int)$bundleAmtRaw) : null;
        $noteEn = trim($_POST['pairing_note_en'] ?? '') ?: null;
        $noteJa = trim($_POST['pairing_note_ja'] ?? '') ?: null;
        $sortOrder = (int)($_POST['sort_order'] ?? 0);
        $isActive = !empty($_POST['is_active']) ? 1 : 0;

        $upd = $pdo->prepare("UPDATE product_pairings SET custom_discount_percent = ?, bundle_discount_amount = ?, pairing_note_en = ?, pairing_note_ja = ?, sort_order = ?, is_active = ? WHERE id = ?");
        $upd->execute([$customPct, $bundleAmt, $noteEn, $noteJa, $sortOrder, $isActive, $pairingId]);

        setFlash('success', adminT('Pairing updated successfully.', 'ペアリング設定を更新しました。'));
        header("Location: pairings.php" . (!empty($_POST['return_filter']) ? '?filter_product=' . (int)$_POST['return_filter'] : ''));
        exit;
    }

    // 4. Toggle Active State
    if ($action === 'toggle_active') {
        $pairingId = (int)($_POST['pairing_id'] ?? 0);
        $upd = $pdo->prepare("UPDATE product_pairings SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?");
        $upd->execute([$pairingId]);
        setFlash('info', adminT('Pairing status toggled.', 'ペアリングの有効状態を切り替えました。'));
        header("Location: pairings.php" . (!empty($_POST['return_filter']) ? '?filter_product=' . (int)$_POST['return_filter'] : ''));
        exit;
    }

    // 5. Delete Pairing
    if ($action === 'delete_pairing') {
        $pairingId = (int)($_POST['pairing_id'] ?? 0);
        $del = $pdo->prepare("DELETE FROM product_pairings WHERE id = ?");
        $del->execute([$pairingId]);
        setFlash('info', adminT('Pairing removed successfully.', 'ペアリングを削除しました。'));
        header("Location: pairings.php" . (!empty($_POST['return_filter']) ? '?filter_product=' . (int)$_POST['return_filter'] : ''));
        exit;
    }
}

// Fetch global settings
$globalSettings = getPairingSettings($pdo);

// Fetch all products categorized (for dropdowns and dynamic selection)
$allProductsStmt = $pdo->query("
    SELECT p.id, p.category_id, p.name_en, p.name_ja, p.price, p.stock, p.availability, p.image,
           c.slug AS category_slug, c.name_en AS category_name_en, c.name_ja AS category_name_ja
    FROM products p
    JOIN categories c ON p.category_id = c.id
    ORDER BY c.sort_order ASC, p.id ASC
");
$allProducts = $allProductsStmt->fetchAll(PDO::FETCH_ASSOC);

$dessertProducts = [];
$drinkProducts = [];
$productMap = [];

foreach ($allProducts as $p) {
    $productMap[$p['id']] = $p;
    if ($p['category_slug'] === 'drinks') {
        $drinkProducts[] = $p;
    } else {
        $dessertProducts[] = $p;
    }
}

// Filter parameter
$filterProduct = isset($_GET['filter_product']) && is_numeric($_GET['filter_product']) ? (int)$_GET['filter_product'] : 0;

// Fetch pairings list with live stock and status
$sql = "
    SELECT pp.*,
           p1.name_en AS main_name_en, p1.name_ja AS main_name_ja, p1.image AS main_image, p1.price AS main_price,
           c1.slug AS main_cat_slug, c1.name_en AS main_cat_name, c1.name_ja AS main_cat_name_ja,
           p2.name_en AS paired_name_en, p2.name_ja AS paired_name_ja, p2.image AS paired_image, 
           p2.price AS paired_price, p2.stock AS paired_stock, p2.availability AS paired_avail,
           c2.slug AS paired_cat_slug, c2.name_en AS paired_cat_name, c2.name_ja AS paired_cat_name_ja
    FROM product_pairings pp
    JOIN products p1 ON pp.product_id = p1.id
    JOIN categories c1 ON p1.category_id = c1.id
    JOIN products p2 ON pp.paired_product_id = p2.id
    JOIN categories c2 ON p2.category_id = c2.id
    WHERE 1=1
";
$params = [];
if ($filterProduct > 0) {
    $sql .= " AND (pp.product_id = ? OR pp.paired_product_id = ?)";
    $params[] = $filterProduct;
    $params[] = $filterProduct;
}
$sql .= " ORDER BY p1.id ASC, pp.sort_order ASC, pp.id ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$pairingsList = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Calculate Dashboard Stats
$totalPairings = count($pairingsList);
$activePairings = 0;
$eligibleDiscountsCount = 0;

foreach ($pairingsList as $pr) {
    if ((int)$pr['is_active'] === 1) {
        $activePairings++;
        if ($globalSettings['enabled'] && (int)$pr['paired_stock'] > $globalSettings['threshold'] && $pr['paired_avail'] !== 'sold_out') {
            $eligibleDiscountsCount++;
        }
    }
}
?>

<div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:16px; margin-bottom:24px;">
    <div>
        <h1 style="font-size:1.85rem; color:var(--color-deep-text); margin:0 0 6px 0;">
            <?= e(adminT('Product Pairing & Inventory Discounts', 'ペアリング・在庫連動割引管理')); ?>
        </h1>
        <p style="color:var(--color-secondary-text); margin:0; font-size:0.95rem;">
            <?= e(adminT(
                'Define bidirectional dessert & drink pairings. Items with high inventory automatically qualify for promotional discounts.',
                'スイーツとドリンクの双方向ペアリングを設定します。在庫数がしきい値を上回る商品は自動的に割引対象となります。'
            )); ?>
        </p>
    </div>
    <div style="display:flex; gap:10px;">
        <a href="#new-pairing-form" class="btn btn-primary"><?= e(adminT('+ Create New Pairing', '+ 新規ペアリングを作成')); ?></a>
        <a href="../public/category.php" target="_blank" class="btn btn-secondary"><?= e(adminT('Preview Storefront', '店舗サイトで確認')); ?> &rarr;</a>
    </div>
</div>

<!-- Stat Cards -->
<div class="stats-grid" style="grid-template-columns: repeat(4, 1fr); margin-bottom:26px;">
    <div class="stat-card">
        <div class="stat-label"><?= e(adminT('Global Discount Switch', '全体割引スイッチ')); ?></div>
        <div class="stat-val" style="font-size:1.6rem; color:<?= $globalSettings['enabled'] ? 'var(--color-success)' : 'var(--color-secondary-text)'; ?>;">
            <?= $globalSettings['enabled']
                ? ('&#10003; ' . e(adminT('Active (' . $globalSettings['default_percent'] . '% OFF)', '有効（' . $globalSettings['default_percent'] . '% OFF）')))
                : ('&#10005; ' . e(adminT('Disabled', '無効'))); ?>
        </div>
        <div style="font-size:0.8rem; color:var(--color-secondary-text);"><?= e(adminT('Inventory-based promotional rule', '在庫連動プロモーション設定')); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label"><?= e(adminT('Min. Stock Threshold', '割引適用しきい値在庫')); ?></div>
        <div class="stat-val" style="font-size:1.6rem;"><?= e(adminT($globalSettings['threshold'] . ' units', $globalSettings['threshold'] . '個')); ?></div>
        <div style="font-size:0.8rem; color:var(--color-secondary-text);"><?= e(adminT('Stock > threshold qualifies for discount', '在庫がしきい値超で割引対象')); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label"><?= e(adminT('Active Pairing Rules', '有効ペアリング数')); ?></div>
        <div class="stat-val" style="font-size:1.6rem; color:var(--color-deep-plum);"><?= $activePairings; ?> / <?= $totalPairings; ?></div>
        <div style="font-size:0.8rem; color:var(--color-secondary-text);"><?= e(adminT('Across desserts & drinks', 'スイーツ・ドリンク全体')); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label"><?= e(adminT('Currently Qualifying (Live)', '現在割引適用中（リアルタイム）')); ?></div>
        <div class="stat-val" style="font-size:1.6rem; color:#2E7D32;"><?= e(adminT($eligibleDiscountsCount . ' pairings', $eligibleDiscountsCount . '件')); ?></div>
        <div style="font-size:0.8rem; color:var(--color-success);"><?= e(adminT('Current inventory exceeds threshold', '現在庫がしきい値を上回っています')); ?></div>
    </div>
</div>

<!-- Top Section: Global Settings Configuration -->
<div class="admin-card" style="margin-bottom:26px; border-left:4px solid var(--color-dusty-rose);">
    <h3 style="font-size:1.2rem; margin-bottom:14px; display:flex; align-items:center; gap:8px;">
        <?= e(adminT('Global Inventory Discount Settings', '在庫連動割引の全体設定')); ?>
    </h3>
    <form action="pairings.php" method="POST" style="display:flex; flex-wrap:wrap; gap:20px; align-items:flex-end;">
        <input type="hidden" name="action" value="update_global_settings">
        <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">

        <div class="form-group" style="margin-bottom:0; min-width:200px;">
            <label class="form-label" style="font-weight:600;"><?= e(adminT('Minimum Inventory Threshold (Units)', '最低在庫しきい値（個）')); ?></label>
            <input type="number" name="pairing_inventory_threshold" class="form-control" min="0" max="1000" value="<?= $globalSettings['threshold']; ?>" required>
            <div style="font-size:0.75rem; color:var(--color-secondary-text); margin-top:4px;"><?= e(adminT('Products with stock strictly greater than this receive discount.', 'この在庫数を超えるおすすめ商品が割引対象になります。')); ?></div>
        </div>

        <div class="form-group" style="margin-bottom:0; min-width:200px;">
            <label class="form-label" style="font-weight:600;"><?= e(adminT('Default Discount Percentage (%)', '標準割引率（%）')); ?></label>
            <div style="position:relative;">
                <input type="number" name="pairing_discount_percent" class="form-control" min="1" max="90" value="<?= $globalSettings['default_percent']; ?>" required style="padding-right:30px;">
                <span style="position:absolute; right:10px; top:50%; transform:translateY(-50%); color:var(--color-secondary-text); font-weight:bold;">%</span>
            </div>
            <div style="font-size:0.75rem; color:var(--color-secondary-text); margin-top:4px;"><?= e(adminT('Applied to paired product when stock meets threshold.', '在庫条件を満たすペアリング商品に適用されます。')); ?></div>
        </div>

        <div class="form-group" style="margin-bottom:0; display:flex; align-items:center; gap:8px; padding-bottom:8px;">
            <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-weight:600;">
                <input type="checkbox" name="pairing_discount_enabled" value="1" <?= $globalSettings['enabled'] ? 'checked' : ''; ?> style="width:18px; height:18px;">
                <?= e(adminT('Enable Inventory-Based Pairing Discounts', '在庫連動ペアリング割引を有効にする')); ?>
            </label>
        </div>

        <div>
            <button type="submit" class="btn btn-primary" style="padding:10px 22px;"><?= e(adminT('Save Global Settings', '全体設定を保存')); ?></button>
        </div>
    </form>
</div>

<!-- Add New Pairing Section -->
<div id="new-pairing-form" class="admin-card" style="margin-bottom:30px; background:#FAF7F6;">
    <h3 style="font-size:1.25rem; margin-bottom:6px;"><?= e(adminT('Create Product Pairing (At least 3 Opposites)', '新規ペアリング作成（3件以上推奨）')); ?></h3>
    <p style="font-size:0.88rem; color:var(--color-secondary-text); margin-bottom:18px;">
        <?= e(adminT(
            'Select a main product (dessert or drink). The system will automatically present opposite category options so you can pair at least 3 complementary items.',
            'メイン商品（スイーツまたはドリンク）を選択すると、対になるカテゴリーの候補が自動表示されます。3件以上のおすすめ商品を選択してください。'
        )); ?>
    </p>

    <form action="pairings.php" method="POST" id="pairForm">
        <input type="hidden" name="action" value="add_pairings">
        <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">

        <div style="display:grid; grid-template-columns:1fr 2fr; gap:24px; margin-bottom:20px;">
            <!-- Step 1: Select Main Product -->
            <div>
                <label class="form-label" style="font-weight:700;"><?= e(adminT('Step 1: Select Main Product', 'ステップ1：メイン商品を選択')); ?> *</label>
                <select name="product_id" id="mainProductSelect" class="form-control" required style="font-size:0.92rem; padding:10px;" onchange="updateOppositeCategoryList();">
                    <option value=""><?= e(adminT('-- Choose a Product --', '-- 商品を選択してください --')); ?></option>
                    <optgroup label="<?= e(adminT('Desserts (Cakes, Macarons, Cookies, etc.)', 'スイーツ（ケーキ・マカロン・焼き菓子など）')); ?>">
                        <?php foreach ($dessertProducts as $dp): ?>
                            <option value="<?= $dp['id']; ?>" data-type="dessert" <?= $filterProduct === (int)$dp['id'] ? 'selected' : ''; ?>>
                                <?= e(adminLocalizedName($dp, 'name_en', 'name_ja')); ?> (<?= e(adminLocalizedName($dp, 'category_name_en', 'category_name_ja')); ?> - <?= e(adminT('Stock:', '在庫:')); ?> <?= $dp['stock']; ?>)
                            </option>
                        <?php endforeach; ?>
                    </optgroup>
                    <optgroup label="<?= e(adminT('Drinks (Cold Brew, Matcha Latte, etc.)', 'ドリンク（コーヒー・抹茶ラテなど）')); ?>">
                        <?php foreach ($drinkProducts as $dr): ?>
                            <option value="<?= $dr['id']; ?>" data-type="drink" <?= $filterProduct === (int)$dr['id'] ? 'selected' : ''; ?>>
                                <?= e(adminLocalizedName($dr, 'name_en', 'name_ja')); ?> (<?= e(adminLocalizedName($dr, 'category_name_en', 'category_name_ja')); ?> - <?= e(adminT('Stock:', '在庫:')); ?> <?= $dr['stock']; ?>)
                            </option>
                        <?php endforeach; ?>
                    </optgroup>
                </select>

                <div style="margin-top:16px;">
                    <label class="form-label" style="font-weight:600;"><?= e(adminT('Custom Discount % (Optional)', '個別割引率 %（任意）')); ?></label>
                    <input type="number" name="custom_discount_percent" class="form-control" placeholder="<?= e(adminT('Leave blank to use global ' . $globalSettings['default_percent'] . '%', '空欄で全体設定（' . $globalSettings['default_percent'] . '%）を適用')); ?>" min="0" max="90">
                    <span style="font-size:0.75rem; color:var(--color-secondary-text);"><?= e(adminT('Optional override for these pairings.', 'これらのペアリングにのみ個別の割引率を上書き設定できます。')); ?></span>
                </div>

                <div style="margin-top:14px;">
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                        <input type="checkbox" name="is_active" value="1" checked style="width:16px; height:16px;">
                        <span><?= e(adminT('Activate pairing immediately', '作成後すぐに有効にする')); ?></span>
                    </label>
                </div>
            </div>

            <!-- Step 2: Select Opposite Products (At least 3 recommended) -->
            <div>
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <label class="form-label" style="font-weight:700; margin:0;" id="oppositeListLabel">
                        <?= e(adminT('Step 2: Choose Recommended Complements (Select at least 3) *', 'ステップ2：おすすめペアリング商品を選択（3件以上推奨）*')); ?>
                    </label>
                    <span id="selectedCountBadge" class="badge" style="background:#FAF0F2; color:var(--color-deep-plum);"><?= e(adminT('0 Selected', '0件選択中')); ?></span>
                </div>

                <div id="oppositeOptionsContainer" style="max-height:280px; overflow-y:auto; border:1px solid var(--color-border); border-radius:var(--radius-sm); padding:12px; background:#FFFFFF;">
                    <p style="color:var(--color-secondary-text); font-size:0.9rem; text-align:center; padding:30px 0;">
                        &larr; <?= e(adminT('Please select a main product on the left first.', 'まず左側からメイン商品を選択してください。')); ?>
                    </p>
                </div>
            </div>
        </div>

        <div style="display:flex; justify-content:flex-end; gap:12px;">
            <button type="submit" class="btn btn-primary" id="savePairingBtn" style="padding:10px 24px;">
                <?= e(adminT('Save Product Pairings', 'ペアリングを保存')); ?>
            </button>
        </div>
    </form>
</div>

<!-- Pairings Management Table -->
<div class="admin-card">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px; margin-bottom:18px;">
        <h3 style="font-size:1.25rem;"><?= e(adminT('Configured Pairings & Real-Time Inventory Status', '設定済みペアリング・リアルタイム在庫状況')); ?></h3>

        <!-- Filter by Product -->
        <form method="GET" action="pairings.php" style="display:flex; gap:10px; align-items:center;">
            <select name="filter_product" class="form-control" style="width:auto; font-size:0.85rem;" onchange="this.form.submit();">
                <option value="0"><?= e(adminT('Show All Products', 'すべての商品を表示')); ?> (<?= count($allProducts); ?>)</option>
                <?php foreach ($allProducts as $p): ?>
                    <option value="<?= $p['id']; ?>" <?= $filterProduct === (int)$p['id'] ? 'selected' : ''; ?>>
                        <?= e(adminLocalizedName($p, 'name_en', 'name_ja')); ?> (<?= e(adminLocalizedName($p, 'category_name_en', 'category_name_ja')); ?>)
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if ($filterProduct > 0): ?>
                <a href="pairings.php" class="btn btn-secondary btn-sm"><?= e(adminT('Reset', 'リセット')); ?></a>
            <?php endif; ?>
        </form>
    </div>

    <div style="overflow-x:auto;">
        <table class="admin-table">
            <thead>
                <tr>
                    <th><?= e(adminT('Main Product', 'メイン商品')); ?></th>
                    <th><?= e(adminT('Recommended Pairing', 'おすすめペアリング商品')); ?></th>
                    <th style="text-align:center;"><?= e(adminT('Current Stock', '現在庫')); ?></th>
                    <th><?= e(adminT('Discount Eligibility (Real-Time)', '割引適用状況（リアルタイム）')); ?></th>
                    <th style="text-align:center;"><?= e(adminT('Discount Rule', '割引ルール')); ?></th>
                    <th style="text-align:center;"><?= e(adminT('Status', '状態')); ?></th>
                    <th style="text-align:right;"><?= e(adminT('Actions', '操作')); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($pairingsList)): ?>
                    <tr>
                        <td colspan="7" style="text-align:center; padding:40px; color:var(--color-secondary-text);">
                            <?= e(adminT('No pairings found for this selection. Create pairings using the form above!', '該当するペアリングがありません。上のフォームから作成してください。')); ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($pairingsList as $pr): 
                        $stock = (int)$pr['paired_stock'];
                        $isSoldOut = ($pr['paired_avail'] === 'sold_out' || $stock <= 0);
                        $isEligible = ($globalSettings['enabled'] && (int)$pr['is_active'] === 1 && $stock > $globalSettings['threshold'] && !$isSoldOut);
                        $discPct = $pr['custom_discount_percent'] !== null ? (int)$pr['custom_discount_percent'] : $globalSettings['default_percent'];
                        $discPrice = max(0, (int)$pr['paired_price'] - (int)round((int)$pr['paired_price'] * ($discPct / 100)));
                        $mainDisplay = adminLocalizedName($pr, 'main_name_en', 'main_name_ja');
                        $pairedDisplay = adminLocalizedName($pr, 'paired_name_en', 'paired_name_ja');
                        $delConfirm = adminT(
                            "Delete pairing between {$pr['main_name_en']} and {$pr['paired_name_en']}?",
                            "「{$mainDisplay}」と「{$pairedDisplay}」のペアリングを削除しますか？"
                        );
                    ?>
                        <tr>
                            <td>
                                <div style="display:flex; align-items:center; gap:10px;">
                                    <img src="../uploads/products/<?= e($pr['main_image']); ?>" onerror="this.src='../assets/images/logo_banner.jpg'" style="width:42px; height:42px; object-fit:cover; border-radius:6px; border:1px solid #EAE0E0;">
                                    <div>
                                        <div style="font-weight:600; font-size:0.9rem;"><?= e($mainDisplay); ?></div>
                                        <span class="badge <?= $pr['main_cat_slug'] === 'drinks' ? 'badge-limited' : 'badge-available'; ?>" style="font-size:0.72rem; padding:1px 6px;">
                                            <?= e(adminLocalizedName($pr, 'main_cat_name', 'main_cat_name_ja')); ?>
                                        </span>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div style="display:flex; align-items:center; gap:10px;">
                                    <img src="../uploads/products/<?= e($pr['paired_image']); ?>" onerror="this.src='../assets/images/logo_banner.jpg'" style="width:42px; height:42px; object-fit:cover; border-radius:6px; border:1px solid #EAE0E0;">
                                    <div>
                                        <div style="font-weight:600; font-size:0.9rem;"><?= e($pairedDisplay); ?></div>
                                        <span class="badge <?= $pr['paired_cat_slug'] === 'drinks' ? 'badge-limited' : 'badge-available'; ?>" style="font-size:0.72rem; padding:1px 6px;">
                                            <?= e(adminLocalizedName($pr, 'paired_cat_name', 'paired_cat_name_ja')); ?>
                                        </span>
                                    </div>
                                </div>
                            </td>
                            <td style="text-align:center;">
                                <strong style="font-size:1.05rem; color:<?= $stock <= 5 ? '#C53030' : ($stock <= 20 ? '#B7791F' : '#22543D'); ?>;">
                                    <?= $stock; ?>
                                </strong>
                                <div style="font-size:0.72rem; color:var(--color-secondary-text);"><?= e(adminT('units', '個')); ?></div>
                            </td>
                            <td>
                                <?php if ($isSoldOut): ?>
                                    <span class="badge" style="background:#FDE8E8; color:#9B1C1C; font-size:0.75rem;">
                                        &#10005; <?= e(adminT('Out of Stock (Omitted)', '売り切れ（非表示）')); ?>
                                    </span>
                                <?php elseif ($isEligible): ?>
                                    <span class="badge" style="background:#EBF5EA; color:#2E7D32; font-weight:700; font-size:0.78rem;">
                                        &#10003; <?= $discPct; ?>% OFF (<?= e(adminT('Stock:', '在庫:')); ?> <?= $stock; ?> &gt; <?= $globalSettings['threshold']; ?>)
                                    </span>
                                    <div style="font-size:0.78rem; margin-top:3px;">
                                        <del style="color:#888;"><?= formatPrice($pr['paired_price']); ?></del>
                                        <strong style="color:#D6336C;"><?= formatPrice($discPrice); ?></strong>
                                    </div>
                                <?php else: ?>
                                    <span class="badge" style="background:#FFF8F0; color:#B7791F; font-size:0.75rem;">
                                        <?= e(adminT("Regular Price (Stock {$stock} ≤ {$globalSettings['threshold']})", "通常価格（在庫 {$stock} ≤ {$globalSettings['threshold']}）")); ?>
                                    </span>
                                    <div style="font-size:0.78rem; color:var(--color-secondary-text); margin-top:3px;">
                                        <?= e(adminT('Price:', '価格:')); ?> <?= formatPrice($pr['paired_price']); ?> <?= e(adminT('(No discount)', '（割引なし）')); ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center;">
                                <?php if ($pr['custom_discount_percent'] !== null): ?>
                                    <span class="badge" style="background:#EDE9FE; color:#5B21B6; font-size:0.75rem;">
                                        <?= e(adminT('Custom', '個別設定')); ?> (<?= (int)$pr['custom_discount_percent']; ?>%)
                                    </span>
                                <?php else: ?>
                                    <span class="badge" style="background:#F3F4F6; color:#4B5563; font-size:0.75rem;">
                                        <?= e(adminT('Default', '標準設定')); ?> (<?= $globalSettings['default_percent']; ?>%)
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center;">
                                <form action="pairings.php" method="POST" style="margin:0; display:inline;">
                                    <input type="hidden" name="action" value="toggle_active">
                                    <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
                                    <input type="hidden" name="pairing_id" value="<?= $pr['id']; ?>">
                                    <input type="hidden" name="return_filter" value="<?= $filterProduct; ?>">
                                    <button type="submit" class="badge <?= (int)$pr['is_active'] === 1 ? 'badge-available' : 'badge-sold-out'; ?>" style="cursor:pointer; border:none; padding:4px 8px;" title="<?= e(adminT('Click to toggle active state', 'クリックして有効・無効を切り替え')); ?>">
                                        <?= e((int)$pr['is_active'] === 1 ? adminT('Active', '有効') : adminT('Disabled', '無効')); ?>
                                    </button>
                                </form>
                            </td>
                            <td style="text-align:right;">
                                <button type="button" class="btn btn-secondary btn-sm" style="padding:4px 8px; font-size:0.78rem;" 
                                        data-id="<?= (int)$pr['id']; ?>"
                                        data-main="<?= e($mainDisplay); ?>"
                                        data-paired="<?= e($pairedDisplay); ?>"
                                        data-custom-pct="<?= e($pr['custom_discount_percent'] ?? ''); ?>"
                                        data-bundle-amt="<?= e($pr['bundle_discount_amount'] ?? ''); ?>"
                                        data-note-en="<?= e($pr['pairing_note_en'] ?? ''); ?>"
                                        data-note-ja="<?= e($pr['pairing_note_ja'] ?? ''); ?>"
                                        data-sort-order="<?= (int)$pr['sort_order']; ?>"
                                        data-is-active="<?= (int)$pr['is_active']; ?>"
                                        onclick="openEditPairingModal(this);">
                                    <?= e(adminT('Edit', '編集')); ?>
                                </button>
                                <form action="pairings.php" method="POST" style="display:inline; margin:0;" onsubmit="return confirm(<?= e(json_encode($delConfirm, JSON_UNESCAPED_UNICODE)); ?>);">
                                    <input type="hidden" name="action" value="delete_pairing">
                                    <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
                                    <input type="hidden" name="pairing_id" value="<?= $pr['id']; ?>">
                                    <input type="hidden" name="return_filter" value="<?= $filterProduct; ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm" style="padding:4px 8px; font-size:0.78rem; color:#C53030;" title="<?= e(adminT('Delete', '削除')); ?>">&#10005;</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Edit Pairing Modal -->
<div id="editPairingModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999; align-items:center; justify-content:center;">
    <div style="background:#FFF; border-radius:var(--radius-md); max-width:480px; width:90%; padding:24px; box-shadow:var(--shadow-hover); position:relative;">
        <h3 style="font-size:1.2rem; margin-bottom:14px;"><?= e(adminT('Edit Product Pairing', 'ペアリング設定を編集')); ?></h3>
        <p id="editPairingDescription" style="font-size:0.9rem; color:var(--color-secondary-text); margin-bottom:16px;"></p>
        
        <form action="pairings.php" method="POST">
            <input type="hidden" name="action" value="edit_pairing">
            <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
            <input type="hidden" name="pairing_id" id="editPairingId" value="0">
            <input type="hidden" name="return_filter" value="<?= $filterProduct; ?>">

            <div class="form-group">
                <label class="form-label"><?= e(adminT('Custom Discount % (leave blank to inherit global ' . $globalSettings['default_percent'] . '%)', '個別割引率 %（空欄で全体設定 ' . $globalSettings['default_percent'] . '% を継承）')); ?></label>
                <input type="number" name="custom_discount_percent" id="editCustomDiscount" class="form-control" min="0" max="90" placeholder="<?= e(adminT('e.g. 15', '例: 15')); ?>">
            </div>

            <div class="form-group">
                <label class="form-label"><?= e(adminT('Fixed Bundle Discount Amount ¥ (optional; overrides % when set)', '固定セット割引額 ¥（任意・入力時は割引率より優先）')); ?></label>
                <input type="number" name="bundle_discount_amount" id="editBundleDiscountAmt" class="form-control" min="0" max="5000" placeholder="<?= e(adminT('e.g. 80', '例: 80')); ?>">
            </div>

            <div class="form-group">
                <label class="form-label"><?= e(adminT('Pairing Note (English)', 'ペアリング説明（英語）')); ?></label>
                <input type="text" name="pairing_note_en" id="editPairingNoteEn" class="form-control" maxlength="255" placeholder="e.g. Sparkling yuzu lifts the bright lemon cream cheese.">
            </div>

            <div class="form-group">
                <label class="form-label"><?= e(adminT('Pairing Note (Japanese)', 'ペアリング説明（日本語）')); ?></label>
                <input type="text" name="pairing_note_ja" id="editPairingNoteJa" class="form-control" maxlength="255" placeholder="例：爽やかなゆずがレモンチーズケーキの風味を引き立てます。">
            </div>

            <div class="form-group">
                <label class="form-label"><?= e(adminT('Display Sort Order', '表示順')); ?></label>
                <input type="number" name="sort_order" id="editSortOrder" class="form-control" min="0" max="100">
            </div>

            <div class="form-group">
                <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                    <input type="checkbox" name="is_active" id="editIsActive" value="1" style="width:16px; height:16px;">
                    <span><?= e(adminT('Active pairing rule', 'このペアリングを有効にする')); ?></span>
                </label>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:20px;">
                <button type="button" class="btn btn-secondary" onclick="closeEditPairingModal();"><?= e(adminT('Cancel', 'キャンセル')); ?></button>
                <button type="submit" class="btn btn-primary"><?= e(adminT('Save Changes', '変更を保存')); ?></button>
            </div>
        </form>
    </div>
</div>

<script>
// JSON catalogs of desserts and drinks
const dessertsCatalog = <?= json_encode($dessertProducts, JSON_UNESCAPED_UNICODE); ?>;
const drinksCatalog = <?= json_encode($drinkProducts, JSON_UNESCAPED_UNICODE); ?>;
const globalThreshold = <?= $globalSettings['threshold']; ?>;
const globalDefaultPct = <?= $globalSettings['default_percent']; ?>;
const IS_ADMIN_JA = <?= isAdminJapanese() ? 'true' : 'false'; ?>;
const PAIR_I18N = <?= json_encode([
    'selectLeftFirst' => adminT('← Please select a main product on the left first.', '← まず左側からメイン商品を選択してください。'),
    'zeroSelected' => adminT('0 Selected', '0件選択中'),
    'selectedSuffix' => adminT(' Selected', '件選択中'),
    'step2Drinks' => adminT('Step 2: Choose Recommended Drinks (Select at least 3) *', 'ステップ2：おすすめドリンクを選択（3件以上推奨）*'),
    'step2Desserts' => adminT('Step 2: Choose Recommended Desserts (Select at least 3) *', 'ステップ2：おすすめスイーツを選択（3件以上推奨）*'),
    'stockPrefix' => adminT('Stock:', '在庫:'),
    'regularLabel' => adminT('Regular', '通常価格'),
], JSON_UNESCAPED_UNICODE); ?>;

function updateOppositeCategoryList() {
    const select = document.getElementById('mainProductSelect');
    const container = document.getElementById('oppositeOptionsContainer');
    const label = document.getElementById('oppositeListLabel');
    const badge = document.getElementById('selectedCountBadge');

    const selectedOption = select.options[select.selectedIndex];
    if (!selectedOption || !selectedOption.value) {
        container.innerHTML = `<p style="color:var(--color-secondary-text); font-size:0.9rem; text-align:center; padding:30px 0;">${PAIR_I18N.selectLeftFirst}</p>`;
        badge.textContent = PAIR_I18N.zeroSelected;
        return;
    }

    const type = selectedOption.getAttribute('data-type');
    const targetCatalog = (type === 'dessert') ? drinksCatalog : dessertsCatalog;

    label.textContent = (type === 'dessert') ? PAIR_I18N.step2Drinks : PAIR_I18N.step2Desserts;

    let html = '<div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">';
    targetCatalog.forEach(p => {
        const isEligible = (parseInt(p.stock) > globalThreshold && p.availability !== 'sold_out');
        const displayName = (IS_ADMIN_JA && p.name_ja) ? p.name_ja : p.name_en;
        const badgeHtml = isEligible 
            ? `<span style="background:#EBF5EA; color:#2E7D32; font-size:0.7rem; font-weight:700; padding:1px 5px; border-radius:3px;">${globalDefaultPct}% OFF (${PAIR_I18N.stockPrefix} ${p.stock})</span>`
            : `<span style="background:#FFF8F0; color:#B7791F; font-size:0.7rem; padding:1px 5px; border-radius:3px;">${PAIR_I18N.regularLabel} (${PAIR_I18N.stockPrefix} ${p.stock})</span>`;

        html += `
            <label style="display:flex; align-items:center; gap:10px; padding:8px 10px; border:1px solid #F0E6E6; border-radius:6px; cursor:pointer; background:#FFFDFD; transition:all 0.15s;" onmouseover="this.style.borderColor='var(--color-dusty-rose)'" onmouseout="this.style.borderColor='#F0E6E6'">
                <input type="checkbox" name="paired_product_ids[]" value="${p.id}" class="pair-checkbox" onchange="updateSelectedCount();" style="width:16px; height:16px;">
                <img src="../uploads/products/${p.image}" onerror="this.src='../assets/images/logo_banner.jpg'" style="width:36px; height:36px; object-fit:cover; border-radius:4px;">
                <div style="flex:1; min-width:0;">
                    <div style="font-weight:600; font-size:0.85rem; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">${displayName}</div>
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-top:2px;">
                        <span style="font-size:0.8rem; font-weight:700; color:var(--color-deep-plum);">¥${Number(p.price).toLocaleString()}</span>
                        ${badgeHtml}
                    </div>
                </div>
            </label>
        `;
    });
    html += '</div>';

    container.innerHTML = html;
    updateSelectedCount();
}

function updateSelectedCount() {
    const checked = document.querySelectorAll('.pair-checkbox:checked').length;
    const badge = document.getElementById('selectedCountBadge');
    badge.textContent = checked + PAIR_I18N.selectedSuffix;
    if (checked >= 3) {
        badge.style.background = '#EBF5EA';
        badge.style.color = '#2E7D32';
    } else {
        badge.style.background = '#FAF0F2';
        badge.style.color = '#C44569';
    }
}

function openEditPairingModal(btn) {
    document.getElementById('editPairingId').value = btn.dataset.id || '0';
    document.getElementById('editPairingDescription').textContent = `${btn.dataset.main || ''} ➔ ${btn.dataset.paired || ''}`;
    document.getElementById('editCustomDiscount').value = btn.dataset.customPct || '';
    document.getElementById('editBundleDiscountAmt').value = btn.dataset.bundleAmt || '';
    document.getElementById('editPairingNoteEn').value = btn.dataset.noteEn || '';
    document.getElementById('editPairingNoteJa').value = btn.dataset.noteJa || '';
    document.getElementById('editSortOrder').value = btn.dataset.sortOrder || '0';
    document.getElementById('editIsActive').checked = (btn.dataset.isActive === '1');
    document.getElementById('editPairingModal').style.display = 'flex';
}

function closeEditPairingModal() {
    document.getElementById('editPairingModal').style.display = 'none';
}

// Initial populate if filter was set
window.addEventListener('DOMContentLoaded', () => {
    const select = document.getElementById('mainProductSelect');
    if (select.value) {
        updateOppositeCategoryList();
    }
});
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
