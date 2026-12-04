<?php
/**
 * Sweet Choice - Admin Products Management (CRUD)
 * Create, Read, Update, Delete desserts with ingredients, allergies, customizations, stock, and secure image upload.
 */

require_once __DIR__ . '/lang.php';
$adminTitle = adminT('Manage Desserts', '商品管理');
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../includes/tags.php';


$action = $_GET['action'] ?? 'list';
$productId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : 0;
$selectedCategoryId = isset($_GET['category']) && is_numeric($_GET['category']) ? (int)$_GET['category'] : 0;
$searchQuery = trim((string)($_GET['q'] ?? ''));
$currentPage = isset($_GET['page']) && is_numeric($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$perPage = 15;

// Fetch all categories dynamically from DB with live product counts (no hardcoded category IDs)
$categoryTabs = $pdo->query("
    SELECT c.id, c.name_en, c.name_ja, c.slug, c.is_active, c.sort_order, COUNT(p.id) AS product_count
    FROM categories c
    LEFT JOIN products p ON p.category_id = c.id
    GROUP BY c.id
    ORDER BY c.sort_order ASC, c.id ASC
")->fetchAll();

$categories = array_values(array_filter($categoryTabs, fn($c) => (int)$c['is_active'] === 1));
$categoryById = [];
foreach ($categoryTabs as $ct) {
    $categoryById[(int)$ct['id']] = $ct;
}
if ($selectedCategoryId > 0 && !isset($categoryById[$selectedCategoryId])) {
    $selectedCategoryId = 0;
}
$selectedCategory = $selectedCategoryId > 0 ? $categoryById[$selectedCategoryId] : null;


$errors = [];


// Handle Product Deletion
if ($action === 'delete' && $productId > 0) {
    if (verifyCsrfToken($_GET['csrf_token'] ?? '')) {
        $del = $pdo->prepare("DELETE FROM products WHERE id = ?");
        $del->execute([$productId]);
        setFlash('success', adminT(
            "Dessert #{$productId} was deleted.",
            "商品 #{$productId} を削除しました。"
        ));
    } else {
        setFlash('danger', adminT("Invalid CSRF token.", "無効なCSRFトークンです。"));
    }
    $redirectUrl = $selectedCategoryId > 0 ? ('products.php?category=' . $selectedCategoryId) : 'products.php';
    header("Location: " . $redirectUrl);
    exit;
}


// Handle Product Create / Update Form POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($action === 'new' || $action === 'edit')) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errors[] = adminT('Session token expired. Please try again.', 'セッショントークンの有効期限が切れました。再度お試しください。');
    } else {
        $categoryId = (int)($_POST['category_id'] ?? 0);
        $nameEn = trim($_POST['name_en'] ?? '');
        $nameJa = trim($_POST['name_ja'] ?? '');
        $descEn = trim($_POST['description_en'] ?? '');
        $descJa = trim($_POST['description_ja'] ?? '');
        $price = max(0, (int)($_POST['price'] ?? 0));
        $isSpecialOffer = !empty($_POST['is_special_offer']) ? 1 : 0;
        $salePriceRaw = trim($_POST['sale_price'] ?? '');
        $salePrice = ($salePriceRaw !== '' && is_numeric($salePriceRaw)) ? max(0, (int)$salePriceRaw) : null;
        $saleStartsAtRaw = trim($_POST['sale_starts_at'] ?? '');
        $saleEndsAtRaw = trim($_POST['sale_ends_at'] ?? '');
        $saleStartsAt = $saleStartsAtRaw !== '' ? date('Y-m-d H:i:s', strtotime($saleStartsAtRaw)) : null;
        $saleEndsAt = $saleEndsAtRaw !== '' ? date('Y-m-d H:i:s', strtotime($saleEndsAtRaw)) : null;
        $stock = max(0, (int)($_POST['stock'] ?? 0));
        $availability = in_array($_POST['availability'] ?? '', ['available', 'limited', 'sold_out'], true) ? $_POST['availability'] : 'available';
        $isPopular = !empty($_POST['is_popular']) ? 1 : 0;
        $selectedTagIdsPost = isset($_POST['tag_ids']) && is_array($_POST['tag_ids']) ? $_POST['tag_ids'] : [];
        $tags = trim($_POST['tags'] ?? '');
        $slug = trim($_POST['slug'] ?? '');


        if (empty($slug)) {
            $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $nameEn));
        }


        if (empty($nameEn) || empty($nameJa) || $categoryId <= 0 || $price <= 0) {
            $errors[] = adminT(
                'Please fill in English Name, Japanese Name, Category, and valid JPY Price.',
                '英語名・日本語名・カテゴリー・有効な価格（円）を入力してください。'
            );
        }

        if ($isSpecialOffer && ($salePrice === null || $salePrice <= 0 || $salePrice >= $price)) {
            $errors[] = adminT(
                'Special Offer Sale Price must be greater than ¥0 and lower than the Original Price.',
                '特別セール価格は ¥1 以上かつ通常価格より低く設定してください。'
            );
        }
        if (!$isSpecialOffer) {
            $salePrice = null;
            $saleStartsAt = null;
            $saleEndsAt = null;
        }


        // Handle Image Upload
        $imageFilename = $_POST['existing_image'] ?? 'prod_strawberry_shortcake.jpg';
        if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
            $uploadRes = handleImageUpload($_FILES['image'], __DIR__ . '/../uploads/products/', 'prod_');
            if ($uploadRes['success']) {
                $imageFilename = $uploadRes['filename'];
            } else {
                $errors[] = $uploadRes['error'];
            }
        }


        if (empty($errors)) {
            try {
                if ($action === 'new') {
                    $checkSlug = $pdo->prepare("SELECT id FROM products WHERE slug = ?");
                    $checkSlug->execute([$slug]);
                    if ($checkSlug->fetch()) {
                        $slug .= '-' . time();
                    }


                    $ins = $pdo->prepare("INSERT INTO products 
                        (category_id, name_en, name_ja, slug, description_en, description_ja, price, sale_price, is_special_offer, sale_starts_at, sale_ends_at, image, stock, availability, is_popular, tags, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
                    $ins->execute([$categoryId, $nameEn, $nameJa, $slug, $descEn, $descJa, $price, $salePrice, $isSpecialOffer, $saleStartsAt, $saleEndsAt, $imageFilename, $stock, $availability, $isPopular, $tags]);
                    $productId = (int)$pdo->lastInsertId();
                    setFlash('success', adminT(
                        "New dessert '{$nameEn}' added successfully!",
                        "新商品「{$nameJa}」を追加しました。"
                    ));
                } else {
                    $upd = $pdo->prepare("UPDATE products SET 
                        category_id = ?, name_en = ?, name_ja = ?, slug = ?, description_en = ?, description_ja = ?, 
                        price = ?, sale_price = ?, is_special_offer = ?, sale_starts_at = ?, sale_ends_at = ?, image = ?, stock = ?, availability = ?, is_popular = ?, tags = ?, updated_at = NOW() 
                        WHERE id = ?");
                    $upd->execute([$categoryId, $nameEn, $nameJa, $slug, $descEn, $descJa, $price, $salePrice, $isSpecialOffer, $saleStartsAt, $saleEndsAt, $imageFilename, $stock, $availability, $isPopular, $tags, $productId]);
                    setFlash('success', adminT(
                        "Dessert '{$nameEn}' updated successfully!",
                        "商品「{$nameJa}」を更新しました。"
                    ));
                }

                // Sync product_tags pivot table (also keeps legacy products.tags synced)
                syncProductTags($pdo, $productId, $selectedTagIdsPost);


            // Save Ingredients
            $pdo->prepare("DELETE FROM product_ingredients WHERE product_id = ?")->execute([$productId]);
            $rawIngs = trim($_POST['ingredients'] ?? '');
            if (!empty($rawIngs)) {
                $ingInsert = $pdo->prepare("INSERT INTO product_ingredients (product_id, ingredient_en, ingredient_ja) VALUES (?, ?, ?)");
                $lines = explode("\n", str_replace("\r", "", $rawIngs));
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line) {
                        $parts = explode('|', $line, 2);
                        $ingEn = trim($parts[0]);
                        $ingJa = isset($parts[1]) ? trim($parts[1]) : $ingEn;
                        $ingInsert->execute([$productId, $ingEn, $ingJa]);
                    }
                }
            }


            // Save Allergies
            $pdo->prepare("DELETE FROM product_allergies WHERE product_id = ?")->execute([$productId]);
            $rawAllergies = trim($_POST['allergies'] ?? '');
            if (!empty($rawAllergies)) {
                $algInsert = $pdo->prepare("INSERT INTO product_allergies (product_id, allergy_en, allergy_ja) VALUES (?, ?, ?)");
                $lines = explode("\n", str_replace("\r", "", $rawAllergies));
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line) {
                        $parts = explode('|', $line, 2);
                        $algEn = trim($parts[0]);
                        $algJa = isset($parts[1]) ? trim($parts[1]) : $algEn;
                        $algInsert->execute([$productId, $algEn, $algJa]);
                    }
                }
            }


            // Save Customizations
            $pdo->prepare("DELETE FROM product_customizations WHERE product_id = ?")->execute([$productId]);
            $rawCustoms = trim($_POST['customizations'] ?? '');
            if (!empty($rawCustoms)) {
                $custInsert = $pdo->prepare("INSERT INTO product_customizations (product_id, group_name_en, group_name_ja, option_name_en, option_name_ja, price_extra, is_default) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $lines = explode("\n", str_replace("\r", "", $rawCustoms));
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line) {
                        // Format: GroupEn|GroupJa|OptionEn|OptionJa|PriceExtra|isDefault
                        $parts = explode('|', $line);
                        if (count($parts) >= 3) {
                            $gEn = trim($parts[0]);
                            $gJa = trim($parts[1]);
                            $oEn = trim($parts[2]);
                            $oJa = isset($parts[3]) ? trim($parts[3]) : $oEn;
                            $pEx = isset($parts[4]) ? (int)trim($parts[4]) : 0;
                            $isDef = isset($parts[5]) && trim($parts[5]) === '1' ? 1 : 0;
                            $custInsert->execute([$productId, $gEn, $gJa, $oEn, $oJa, $pEx, $isDef]);
                        }
                    }
                }
            }


            header("Location: products.php");
            exit;
        } catch (PDOException $e) {
            $errors[] = adminT('Database error: ', 'データベースエラー: ') . $e->getMessage();
        }
    }
}
}


// Prepare Data for Edit / New Mode
$product = [
    'id' => 0, 'category_id' => $selectedCategoryId, 'name_en' => '', 'name_ja' => '', 'slug' => '',
    'description_en' => '', 'description_ja' => '', 'price' => 600, 'sale_price' => null,
    'is_special_offer' => 0, 'sale_starts_at' => null, 'sale_ends_at' => null, 'stock' => 20,
    'availability' => 'available', 'is_popular' => 0, 'tags' => '', 'image' => ''
];
$ingredientsText = '';
$allergiesText = '';
$customizationsText = '';
$selectedTagIds = [];
$groupedTags = [
    'feeling' => [],
    'flavor' => [],
    'unassigned' => [],
];
foreach (getAllTagsWithCounts($pdo) as $tagRow) {
    $catKey = $tagRow['category'] ?? 'unassigned';
    if (!isset($groupedTags[$catKey])) {
        $catKey = 'unassigned';
    }
    $groupedTags[$catKey][] = $tagRow;
}


if ($action === 'edit' && $productId > 0) {
    $stmt = $pdo->prepare("SELECT * FROM products WHERE id = ?");
    $stmt->execute([$productId]);
    $p = $stmt->fetch();
    if ($p) {
        $product = $p;
        $selectedTagIds = getProductTagIds($pdo, $productId);


        // Fetch ingredients as text lines
        $ingList = $pdo->prepare("SELECT * FROM product_ingredients WHERE product_id = ?");
        $ingList->execute([$productId]);
        $lines = [];
        foreach ($ingList->fetchAll() as $ing) {
            $lines[] = $ing['ingredient_en'] . '|' . $ing['ingredient_ja'];
        }
        $ingredientsText = implode("\n", $lines);


        // Fetch allergies as text lines
        $algList = $pdo->prepare("SELECT * FROM product_allergies WHERE product_id = ?");
        $algList->execute([$productId]);
        $lines = [];
        foreach ($algList->fetchAll() as $alg) {
            $lines[] = $alg['allergy_en'] . '|' . $alg['allergy_ja'];
        }
        $allergiesText = implode("\n", $lines);


        // Fetch customizations as text lines
        $cList = $pdo->prepare("SELECT * FROM product_customizations WHERE product_id = ?");
        $cList->execute([$productId]);
        $lines = [];
        foreach ($cList->fetchAll() as $c) {
            $lines[] = "{$c['group_name_en']}|{$c['group_name_ja']}|{$c['option_name_en']}|{$c['option_name_ja']}|{$c['price_extra']}|{$c['is_default']}";
        }
        $customizationsText = implode("\n", $lines);
    }
}


// Fetch filtered & paginated products for 'list' view
$totalAllProducts = (int)$pdo->query("SELECT COUNT(*) FROM products")->fetchColumn();

$whereClauses = [];
$whereParams = [];
if ($selectedCategoryId > 0) {
    $whereClauses[] = "p.category_id = ?";
    $whereParams[] = $selectedCategoryId;
}
if ($searchQuery !== '') {
    $whereClauses[] = "(p.name_en LIKE ? OR p.name_ja LIKE ?)";
    $likeParam = '%' . $searchQuery . '%';
    $whereParams[] = $likeParam;
    $whereParams[] = $likeParam;
}
$whereSql = !empty($whereClauses) ? ('WHERE ' . implode(' AND ', $whereClauses)) : '';

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM products p {$whereSql}");
$countStmt->execute($whereParams);
$filteredTotal = (int)$countStmt->fetchColumn();

$totalPages = max(1, (int)ceil($filteredTotal / $perPage));
if ($currentPage > $totalPages) {
    $currentPage = $totalPages;
}
$offset = ($currentPage - 1) * $perPage;

$listStmt = $pdo->prepare("
    SELECT p.*, c.name_en AS category_name, c.name_ja AS category_name_ja
    FROM products p
    JOIN categories c ON p.category_id = c.id
    {$whereSql}
    ORDER BY p.id DESC
    LIMIT {$perPage} OFFSET {$offset}
");
$listStmt->execute($whereParams);
$allProducts = $listStmt->fetchAll();

// Helper to build list URLs preserving category & search query
$buildListUrl = function (?int $catId = null, ?string $q = null, int $page = 1) use ($selectedCategoryId, $searchQuery): string {
    $params = [];
    $targetCat = ($catId === null) ? $selectedCategoryId : $catId;
    $targetQ = ($q === null) ? $searchQuery : $q;
    if ($targetCat > 0) {
        $params['category'] = $targetCat;
    }
    if ($targetQ !== '') {
        $params['q'] = $targetQ;
    }
    if ($page > 1) {
        $params['page'] = $page;
    }
    return 'products.php' . (!empty($params) ? ('?' . http_build_query($params)) : '');
};
?>


<?php if ($action === 'new' || $action === 'edit'): ?>
    <!-- Form View -->
    <div class="admin-card" style="max-width:960px; margin:0 auto;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px; padding-bottom:12px; border-bottom:1px solid var(--color-border);">
            <h2 style="font-size:1.4rem;">
                <?= e($action === 'new'
                    ? adminT('Add New Dessert', '新商品を追加')
                    : adminT('Edit Dessert #' . $product['id'], '商品を編集 #' . $product['id'])); ?>
            </h2>
            <a href="products.php" class="btn btn-secondary btn-sm">&larr; <?= e(adminT('Back to Products', '商品一覧に戻る')); ?></a>
        </div>


        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger">
                <ul style="margin-left:20px;">
                    <?php foreach ($errors as $err): ?>
                        <li><?= e($err); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>


        <form action="products.php?action=<?= $action; ?>&id=<?= $productId; ?>" method="POST" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
            <input type="hidden" name="existing_image" value="<?= e($product['image']); ?>">


            <div class="form-row">
                <div class="form-group">
                    <label class="form-label"><?= e(adminT('Category', 'カテゴリー')); ?> *</label>
                    <select name="category_id" class="form-control" required>
                        <?php if ($action === 'new' && (int)$product['category_id'] <= 0): ?>
                            <option value=""><?= e(adminT('-- Select a Category --', '-- カテゴリーを選択 --')); ?></option>
                        <?php endif; ?>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= $cat['id']; ?>" <?= (int)$product['category_id'] === (int)$cat['id'] ? 'selected' : ''; ?>>
                                <?= e(isAdminJapanese() ? ($cat['name_ja'] . ' (' . $cat['name_en'] . ')') : ($cat['name_en'] . ' (' . $cat['name_ja'] . ')')); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label"><?= e(adminT('Original Price (Japanese Yen ¥ / JPY)', '通常価格（円 / JPY）')); ?> *</label>
                    <input type="number" name="price" class="form-control" required min="0" step="10" value="<?= $product['price']; ?>" placeholder="680">
                </div>
            </div>

            <!-- Individual Special Offer Pricing (Synchronized across ALL pages) -->
            <div style="background:#FFF8FA; border:1px solid var(--color-dusty-rose-border); border-radius:var(--radius-sm); padding:16px; margin-bottom:18px;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
                    <label style="cursor:pointer; display:flex; align-items:center; gap:8px; margin:0;">
                        <input type="checkbox" name="is_special_offer" value="1" <?= !empty($product['is_special_offer']) ? 'checked' : ''; ?>>
                        <strong><?= e(adminT('Activate Individual Special Offer Sale Price', '個別スペシャルオファー（セール価格）を有効にする')); ?></strong>
                    </label>
                    <span style="font-size:0.78rem; color:var(--color-secondary-text);">
                        <?= e(adminT(
                            'Synchronized automatically across Special Offers, Categories, Search, Cart & Checkout.',
                            'スペシャルオファー・カテゴリー・検索・カート・チェックアウト全体に自動反映されます。'
                        )); ?>
                    </span>
                </div>
                <div class="form-row">
                    <div class="form-group" style="margin-bottom:0;">
                        <label class="form-label"><?= e(adminT('Sale Price (JPY, must be < Original Price)', 'セール価格（円・通常価格より低く設定）')); ?></label>
                        <input type="number" name="sale_price" class="form-control" min="0" step="10" value="<?= e($product['sale_price'] !== null ? (string)$product['sale_price'] : ''); ?>" placeholder="<?= e(adminT('e.g. 550', '例: 550')); ?>">
                    </div>
                    <div class="form-group" style="margin-bottom:0;">
                        <label class="form-label"><?= e(adminT('Sale End Date & Time (Optional — auto-restores original price after expiry)', 'セール終了日時（任意・期限後は通常価格に自動復帰）')); ?></label>
                        <input type="datetime-local" name="sale_ends_at" class="form-control" value="<?= !empty($product['sale_ends_at']) ? date('Y-m-d\TH:i', strtotime($product['sale_ends_at'])) : ''; ?>">
                    </div>
                </div>
            </div>


            <div class="form-row">
                <div class="form-group">
                    <label class="form-label"><?= e(adminT('Product Name (English)', '商品名（英語）')); ?> *</label>
                    <input type="text" name="name_en" class="form-control" required value="<?= e($product['name_en']); ?>" placeholder="Strawberry Shortcake">
                </div>
                <div class="form-group">
                    <label class="form-label"><?= e(adminT('Product Name (Japanese)', '商品名（日本語）')); ?> *</label>
                    <input type="text" name="name_ja" class="form-control" required value="<?= e($product['name_ja']); ?>" placeholder="極上いちごのショートケーキ">
                </div>
            </div>


            <div class="form-row">
                <div class="form-group">
                    <label class="form-label"><?= e(adminT('Stock Quantity', '在庫数')); ?> *</label>
                    <input type="number" name="stock" class="form-control" required min="0" value="<?= $product['stock']; ?>">
                </div>
                <div class="form-group">
                    <label class="form-label"><?= e(adminT('Availability Status', '販売ステータス')); ?> *</label>
                    <select name="availability" class="form-control">
                        <option value="available" <?= $product['availability'] === 'available' ? 'selected' : ''; ?>><?= e(adminT('Available', '販売中')); ?></option>
                        <option value="limited" <?= $product['availability'] === 'limited' ? 'selected' : ''; ?>><?= e(adminT('Limited Stock', '残りわずか')); ?></option>
                        <option value="sold_out" <?= $product['availability'] === 'sold_out' ? 'selected' : ''; ?>><?= e(adminT('Sold Out', '売り切れ')); ?></option>
                    </select>
                </div>
            </div>


            <div class="form-row">
                <div class="form-group">
                    <label class="form-label"><?= e(adminT('Description (English)', '商品説明（英語）')); ?></label>
                    <textarea name="description_en" rows="3" class="form-control"><?= e($product['description_en']); ?></textarea>
                </div>
                <div class="form-group">
                    <label class="form-label"><?= e(adminT('Description (Japanese)', '商品説明（日本語）')); ?></label>
                    <textarea name="description_ja" rows="3" class="form-control"><?= e($product['description_ja']); ?></textarea>
                </div>
            </div>


            <div class="form-group">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:8px;">
                    <label class="form-label" style="margin-bottom:0;"><?= e(adminT('AI Sommelier Recommendation Tags', 'AIソムリエおすすめタグ')); ?></label>
                    <button type="button" id="open-add-tag-btn" class="btn btn-secondary btn-sm" style="padding:5px 12px; font-size:0.8rem;">
                        <?= e(adminT('+ Add New Tag', '+ 新しいタグを追加')); ?>
                    </button>
                </div>

                <!-- Inline "+ Add New Tag" collapsible panel -->
                <div id="inline-add-tag-panel" style="display:none; background:#FAF5F5; border:1px solid var(--color-border); border-radius:10px; padding:14px; margin-bottom:14px;">
                    <div style="font-size:0.84rem; font-weight:600; color:var(--color-deep-plum); margin-bottom:10px;">
                        <?= e(adminT('Create New Bilingual Tag', '新しいバイリンガルタグを作成')); ?>
                        <span style="font-weight:400; color:var(--color-secondary-text);"><?= e(adminT('(saved as OFF on homepage by default)', '（初期設定はトップページ非表示）')); ?></span>
                    </div>
                    <div style="display:grid; grid-template-columns:1fr 1fr 160px auto; gap:10px; align-items:end;">
                        <div>
                            <label style="font-size:0.78rem; display:block; margin-bottom:4px;"><?= e(adminT('English Name', '英語名')); ?> *</label>
                            <input type="text" id="new-tag-en" class="form-control" placeholder="<?= e(adminT('e.g. Matcha', '例: Matcha')); ?>">
                        </div>
                        <div>
                            <label style="font-size:0.78rem; display:block; margin-bottom:4px;"><?= e(adminT('Japanese Name (日本語)', '日本語名')); ?></label>
                            <input type="text" id="new-tag-ja" class="form-control" placeholder="<?= e(adminT('e.g. 抹茶', '例: 抹茶')); ?>">
                        </div>
                        <div>
                            <label style="font-size:0.78rem; display:block; margin-bottom:4px;"><?= e(adminT('Category', 'カテゴリー')); ?></label>
                            <select id="new-tag-cat" class="form-control">
                                <option value="flavor"><?= e(adminT('Flavor (Step 2)', 'フレーバー（ステップ2）')); ?></option>
                                <option value="feeling"><?= e(adminT('Feeling (Step 1)', '気分（ステップ1）')); ?></option>
                            </select>
                        </div>
                        <div style="display:flex; gap:6px;">
                            <button type="button" id="save-new-tag-btn" class="btn btn-primary btn-sm"><?= e(adminT('Add', '追加')); ?></button>
                            <button type="button" id="cancel-new-tag-btn" class="btn btn-secondary btn-sm"><?= e(adminT('Cancel', 'キャンセル')); ?></button>
                        </div>
                    </div>
                    <div id="new-tag-feedback" style="font-size:0.8rem; margin-top:8px;"></div>
                </div>

                <style>
                    .admin-tag-group {
                        background: #FFFDFC;
                        border: 1px solid var(--color-border);
                        border-radius: 10px;
                        padding: 12px 14px;
                        margin-bottom: 10px;
                    }
                    .admin-tag-group-title {
                        font-size: 0.78rem;
                        font-weight: 700;
                        text-transform: uppercase;
                        letter-spacing: 0.6px;
                        color: var(--color-secondary-text);
                        margin-bottom: 8px;
                    }
                    .admin-tag-pills-wrap {
                        display: flex;
                        flex-wrap: wrap;
                        gap: 8px;
                    }
                    .admin-tag-pill {
                        display: inline-flex;
                        align-items: center;
                        gap: 6px;
                        padding: 6px 12px;
                        border-radius: 999px;
                        border: 1.5px solid #E4D4D6;
                        background: #FFFFFF;
                        color: #4A383B;
                        font-size: 0.82rem;
                        font-weight: 500;
                        cursor: pointer;
                        user-select: none;
                        transition: all 0.15s ease;
                    }
                    .admin-tag-pill input[type="checkbox"] {
                        display: none;
                    }
                    .admin-tag-pill:hover {
                        border-color: #C87B87;
                        background: #FFF6F7;
                    }
                    .admin-tag-pill.selected {
                        background: #C87B87;
                        border-color: #C87B87;
                        color: #FFFFFF;
                        font-weight: 600;
                    }
                </style>

                <?php
                $tagGroupMeta = [
                    'feeling'    => adminT('Feeling (Step 1)', '気分（ステップ1）'),
                    'flavor'     => adminT('Flavor (Step 2)', 'フレーバー（ステップ2）'),
                    'unassigned' => adminT('Other / Unassigned', 'その他・未分類'),
                ];
                foreach ($tagGroupMeta as $groupKey => $groupHeading): ?>
                    <div class="admin-tag-group">
                        <div class="admin-tag-group-title"><?= e($groupHeading); ?></div>
                        <div class="admin-tag-pills-wrap" id="tag-group-<?= e($groupKey); ?>">
                            <?php foreach ($groupedTags[$groupKey] as $t):
                                $isChecked = in_array((int)$t['id'], $selectedTagIds, true);
                            ?>
                                <label class="admin-tag-pill <?= $isChecked ? 'selected' : ''; ?>">
                                    <input type="checkbox" name="tag_ids[]" value="<?= (int)$t['id']; ?>" <?= $isChecked ? 'checked' : ''; ?>>
                                    <span><?= e(formatTagBilingualLabel($t)); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
                <div style="font-size:0.78rem; color:var(--color-secondary-text); margin-top:4px;">
                    <?php if (isAdminJapanese()): ?>
                        タグをクリックして「気分」「フレーバー」タグを割り当てます。トップページ表示設定や重複統合は <a href="tags.php" style="color:var(--color-accent-rose); text-decoration:underline;">タグ管理ページ</a> で行えます。
                    <?php else: ?>
                        Click pills to assign Feeling &amp; Flavor tags. Manage homepage visibility and merge duplicates on the <a href="tags.php" style="color:var(--color-accent-rose); text-decoration:underline;">Tags page</a>.
                    <?php endif; ?>
                </div>
            </div>

            <script>
            (function() {
                const PROD_TAG_I18N = <?= json_encode([
                    'enterEn' => adminT('Please enter an English tag name.', '英語のタグ名を入力してください。'),
                    'saving' => adminT('Saving tag...', 'タグを保存しています...'),
                    'existed' => adminT('Existing tag selected!', '既存のタグを選択しました。'),
                    'created' => adminT('Tag created (OFF by default) & selected!', 'タグを作成（初期設定OFF）し、選択状態にしました。'),
                    'failed' => adminT('Could not create tag.', 'タグを作成できませんでした。'),
                    'netErr' => adminT('Network error creating tag.', 'タグの作成中に通信エラーが発生しました。'),
                ], JSON_UNESCAPED_UNICODE); ?>;

                function bindTagPill(label) {
                    const cb = label.querySelector('input[type="checkbox"]');
                    if (!cb) return;
                    cb.addEventListener('change', () => {
                        label.classList.toggle('selected', cb.checked);
                    });
                }
                document.querySelectorAll('.admin-tag-pill').forEach(bindTagPill);

                const openBtn = document.getElementById('open-add-tag-btn');
                const panel = document.getElementById('inline-add-tag-panel');
                const cancelBtn = document.getElementById('cancel-new-tag-btn');
                const saveBtn = document.getElementById('save-new-tag-btn');
                const feedback = document.getElementById('new-tag-feedback');
                const inputEn = document.getElementById('new-tag-en');
                const inputJa = document.getElementById('new-tag-ja');
                const selectCat = document.getElementById('new-tag-cat');
                const csrfInput = document.querySelector('input[name="csrf_token"]');

                if (openBtn && panel) {
                    openBtn.addEventListener('click', () => {
                        panel.style.display = panel.style.display === 'none' ? 'block' : 'none';
                        if (panel.style.display === 'block') inputEn.focus();
                    });
                }
                if (cancelBtn && panel) {
                    cancelBtn.addEventListener('click', () => {
                        panel.style.display = 'none';
                        feedback.textContent = '';
                    });
                }
                if (saveBtn) {
                    saveBtn.addEventListener('click', async () => {
                        const nameEn = (inputEn.value || '').trim();
                        const nameJa = (inputJa.value || '').trim();
                        const category = selectCat.value;
                        if (!nameEn) {
                            feedback.style.color = '#A93B4B';
                            feedback.textContent = PROD_TAG_I18N.enterEn;
                            return;
                        }
                        saveBtn.disabled = true;
                        feedback.style.color = '#6F595C';
                        feedback.textContent = PROD_TAG_I18N.saving;

                        try {
                            const body = new URLSearchParams({
                                csrf_token: csrfInput ? csrfInput.value : '',
                                ajax: '1',
                                action: 'create_tag',
                                name_en: nameEn,
                                name_ja: nameJa,
                                category: category
                            });
                            const res = await fetch('tags.php', {
                                method: 'POST',
                                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                                body
                            });
                            const data = await res.json();
                            if (data.success && data.tag) {
                                const tag = data.tag;
                                const existingCb = document.querySelector(`input[name="tag_ids[]"][value="${tag.id}"]`);
                                if (existingCb) {
                                    existingCb.checked = true;
                                    existingCb.closest('.admin-tag-pill').classList.add('selected');
                                } else {
                                    const container = document.getElementById('tag-group-' + (tag.category || 'unassigned')) || document.getElementById('tag-group-unassigned');
                                    const pill = document.createElement('label');
                                    pill.className = 'admin-tag-pill selected';
                                    const labelText = tag.name_ja && tag.name_ja !== tag.name_en ? `${tag.name_en} / ${tag.name_ja}` : tag.name_en;
                                    const cb = document.createElement('input');
                                    cb.type = 'checkbox';
                                    cb.name = 'tag_ids[]';
                                    cb.value = String(tag.id);
                                    cb.checked = true;
                                    const span = document.createElement('span');
                                    span.textContent = labelText;
                                    pill.appendChild(cb);
                                    pill.appendChild(span);
                                    bindTagPill(pill);
                                    container.appendChild(pill);
                                }
                                inputEn.value = '';
                                inputJa.value = '';
                                feedback.style.color = '#1F6E3D';
                                feedback.textContent = data.existed ? PROD_TAG_I18N.existed : PROD_TAG_I18N.created;
                            } else {
                                feedback.style.color = '#A93B4B';
                                feedback.textContent = data.error || PROD_TAG_I18N.failed;
                            }
                        } catch (err) {
                            feedback.style.color = '#A93B4B';
                            feedback.textContent = PROD_TAG_I18N.netErr;
                        } finally {
                            saveBtn.disabled = false;
                        }
                    });
                }
            })();
            </script>


            <div class="form-row">
                <div class="form-group">
                    <label class="form-label"><?= e(adminT('Dessert Image (Upload File)', '商品画像（ファイルアップロード）')); ?></label>
                    <input type="file" name="image" class="form-control" accept="image/*">
                    <?php if (!empty($product['image'])): ?>
                        <div style="margin-top:8px; display:flex; align-items:center; gap:10px;">
                            <img src="../uploads/products/<?= e($product['image']); ?>" style="width:60px; height:60px; border-radius:6px; object-fit:cover;">
                            <span style="font-size:0.8rem; color:var(--color-secondary-text);"><?= e(adminT('Current:', '現在の画像:')); ?> <?= e($product['image']); ?></span>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="form-group" style="display:flex; align-items:center; gap:10px; margin-top:28px;">
                    <label style="cursor:pointer; display:flex; align-items:center; gap:8px;">
                        <input type="checkbox" name="is_popular" value="1" <?= !empty($product['is_popular']) ? 'checked' : ''; ?>>
                        <strong><?= e(adminT('Feature in Popular Items Section on Home Page', 'トップページの「人気商品」セクションに掲載する')); ?></strong>
                    </label>
                </div>
            </div>


            <hr style="margin:24px 0; border:none; border-top:1px solid var(--color-border);">


            <!-- Associated Ingredients -->
            <div class="form-group">
                <label class="form-label"><?= adminT('Ingredients (Format: <code>English|Japanese</code> per line)', '原材料（1行ごとに <code>英語|日本語</code> 形式で入力）'); ?></label>
                <textarea name="ingredients" rows="3" class="form-control" placeholder="Hokkaido Fresh Cream|北海道産生クリーム&#10;Organic Wheat Flour|国産小麦粉"><?= e($ingredientsText); ?></textarea>
            </div>


            <!-- Associated Allergies -->
            <div class="form-group">
                <label class="form-label"><?= adminT('Allergies (Format: <code>English|Japanese</code> per line)', 'アレルゲン（1行ごとに <code>英語|日本語</code> 形式で入力）'); ?></label>
                <textarea name="allergies" rows="2" class="form-control" placeholder="Milk|乳&#10;Eggs|卵&#10;Wheat|小麦"><?= e($allergiesText); ?></textarea>
            </div>


            <!-- Associated Customizations -->
            <div class="form-group">
                <label class="form-label"><?= adminT('Customization Options (Format: <code>GroupEn|GroupJa|OptionEn|OptionJa|PriceExtraJPY|isDefault(1/0)</code> per line)', 'カスタマイズオプション（1行ごとに <code>グループ英語|グループ日本語|選択肢英語|選択肢日本語|追加料金(円)|初期選択(1/0)</code> 形式で入力）'); ?></label>
                <textarea name="customizations" rows="4" class="form-control" placeholder="Size|サイズ|Petite (4-inch)|プチ (4号)|0|1&#10;Size|サイズ|Classic Medium (6-inch)|ミディアム (6号)|800|0&#10;Message Plaque|メッセージプレート|Happy Birthday|Happy Birthday|150|0"><?= e($customizationsText); ?></textarea>
            </div>


            <div style="margin-top:24px; display:flex; gap:14px;">
                <button type="submit" class="btn btn-primary btn-lg"><?= e(adminT('Save Dessert', '商品を保存')); ?></button>
                <a href="products.php" class="btn btn-secondary btn-lg"><?= e(adminT('Cancel', 'キャンセル')); ?></a>
            </div>
        </form>
    </div>


<?php else: ?>
    <!-- Products List View -->
    <style>
        .prod-cat-tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 18px;
            padding-bottom: 16px;
            border-bottom: 1px solid var(--color-border-light);
        }
        .prod-cat-tab {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 14px;
            border-radius: 999px;
            border: 1.5px solid var(--color-border);
            background: #FFFDFC;
            color: var(--color-deep-plum);
            font-size: 0.84rem;
            font-weight: 600;
            text-decoration: none;
            transition: all 0.16s ease;
            white-space: nowrap;
        }
        .prod-cat-tab:hover {
            border-color: #C87B87;
            background: #FFF5F6;
            color: var(--color-deep-plum);
        }
        .prod-cat-tab.active {
            background: #C87B87;
            border-color: #C87B87;
            color: #FFFFFF;
        }
        .prod-cat-count {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 1px 7px;
            border-radius: 999px;
            font-size: 0.76rem;
            font-weight: 700;
            background: rgba(45, 34, 36, 0.08);
            color: inherit;
        }
        .prod-cat-tab.active .prod-cat-count {
            background: rgba(255, 255, 255, 0.24);
            color: #FFFFFF;
        }
        .prod-toolbar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 16px;
        }
        .prod-search-form {
            display: flex;
            align-items: center;
            gap: 8px;
            flex: 1;
            max-width: 440px;
        }
        .prod-search-input {
            flex: 1;
            padding: 8px 14px;
            border: 1.5px solid var(--color-border);
            border-radius: 999px;
            font-size: 0.86rem;
            background: #FFFDFC;
            min-width: 180px;
        }
        .prod-pagination {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-top: 20px;
            padding-top: 16px;
            border-top: 1px solid var(--color-border-light);
        }
        .prod-page-links {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            align-items: center;
        }
        .prod-page-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 34px;
            height: 34px;
            padding: 0 10px;
            border-radius: 8px;
            border: 1px solid var(--color-border);
            background: #FFFFFF;
            color: var(--color-deep-plum);
            font-size: 0.84rem;
            font-weight: 600;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .prod-page-btn:hover {
            border-color: #C87B87;
            background: #FFF5F6;
        }
        .prod-page-btn.active {
            background: #C87B87;
            border-color: #C87B87;
            color: #FFFFFF;
        }
        .prod-page-btn.disabled {
            opacity: 0.45;
            pointer-events: none;
        }
    </style>

    <?php
    $addNewUrl = $selectedCategoryId > 0
        ? ('products.php?action=new&category=' . $selectedCategoryId)
        : 'products.php?action=new';
    $selectedCatDisplay = $selectedCategory ? adminLocalizedName($selectedCategory, 'name_en', 'name_ja') : '';
    $headingTitle = $selectedCategory
        ? ($selectedCatDisplay . ' (' . $filteredTotal . ')')
        : (adminT('All Products', '商品一覧') . ' (' . $filteredTotal . ')');
    ?>

    <div class="admin-card">
        <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:14px; margin-bottom:18px;">
            <div>
                <h2 style="font-size:1.4rem; color:var(--color-deep-plum); margin:0 0 4px;">
                    <?= e($headingTitle); ?>
                </h2>
                <p style="font-size:0.85rem; color:var(--color-secondary-text); margin:0;">
                    <?= e(adminT(
                        'Manage artisan confections by category, stock levels, JPY pricing, and AI recommendation tags.',
                        'カテゴリー・在庫数・販売価格（円）・AIおすすめタグごとに商品を管理します。'
                    )); ?>
                </p>
            </div>
            <div style="display:flex; flex-wrap:wrap; gap:10px; align-items:center;">
                <a href="categories.php" class="btn btn-secondary btn-sm"><?= e(adminT('Manage Categories', 'カテゴリー管理')); ?></a>
                <a href="<?= e($addNewUrl); ?>" class="btn btn-primary"><?= e(adminT('+ Add New Product', '+ 新商品を追加')); ?></a>
            </div>
        </div>

        <!-- Category Tabs (loaded dynamically from DB) -->
        <nav class="prod-cat-tabs" aria-label="<?= e(adminT('Product Categories', '商品カテゴリー')); ?>">
            <a href="<?= e($buildListUrl(0, $searchQuery, 1)); ?>"
               class="prod-cat-tab <?= $selectedCategoryId === 0 ? 'active' : ''; ?>">
                <span><?= e(adminT('All Products', 'すべて')); ?></span>
                <span class="prod-cat-count"><?= $totalAllProducts; ?></span>
            </a>
            <?php foreach ($categoryTabs as $ct):
                $cId = (int)$ct['id'];
                $isActiveTab = ($selectedCategoryId === $cId);
            ?>
                <a href="<?= e($buildListUrl($cId, $searchQuery, 1)); ?>"
                   class="prod-cat-tab <?= $isActiveTab ? 'active' : ''; ?>"
                   title="<?= e($ct['name_en'] . (!empty($ct['name_ja']) ? ' / ' . $ct['name_ja'] : '')); ?>">
                    <span><?= e(adminLocalizedName($ct, 'name_en', 'name_ja')); ?></span>
                    <span class="prod-cat-count"><?= (int)$ct['product_count']; ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <!-- Search & Summary Toolbar -->
        <div class="prod-toolbar">
            <form method="GET" action="products.php" class="prod-search-form">
                <?php if ($selectedCategoryId > 0): ?>
                    <input type="hidden" name="category" value="<?= $selectedCategoryId; ?>">
                <?php endif; ?>
                <input type="search"
                       name="q"
                       class="prod-search-input"
                       value="<?= e($searchQuery); ?>"
                       placeholder="<?= e(adminT('Search by English or Japanese name (例: 抹茶, Cake)...', '商品名（日本語・英語）で検索（例: 抹茶, Cake）...')); ?>">
                <button type="submit" class="btn btn-secondary btn-sm"><?= e(adminT('Search', '検索')); ?></button>
                <?php if ($searchQuery !== ''): ?>
                    <a href="<?= e($buildListUrl($selectedCategoryId, '', 1)); ?>" class="btn btn-secondary btn-sm"><?= e(adminT('Clear', 'クリア')); ?></a>
                <?php endif; ?>
            </form>

            <div style="font-size:0.83rem; color:var(--color-secondary-text);">
                <?php if ($filteredTotal > 0): ?>
                    <?php if (isAdminJapanese()): ?>
                        全 <strong><?= $filteredTotal; ?></strong> 件中 <strong><?= $offset + 1; ?>–<?= min($offset + $perPage, $filteredTotal); ?></strong> 件を表示
                        <?php if ($selectedCategory): ?>（<strong><?= e($selectedCatDisplay); ?></strong>）<?php endif; ?>
                    <?php else: ?>
                        Showing <strong><?= $offset + 1; ?>–<?= min($offset + $perPage, $filteredTotal); ?></strong> of <strong><?= $filteredTotal; ?></strong> product(s)
                        <?php if ($selectedCategory): ?> in <strong><?= e($selectedCatDisplay); ?></strong><?php endif; ?>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if (isAdminJapanese()): ?>
                        <strong>0</strong> 件の商品
                    <?php else: ?>
                        Showing <strong>0</strong> products
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <?php if (empty($allProducts)): ?>
            <div style="text-align:center; padding:42px 20px; color:var(--color-secondary-text); background:#FFFDFC; border:1px dashed var(--color-border); border-radius:10px;">
                <p style="font-size:0.96rem; margin-bottom:12px;">
                    <?php if ($searchQuery !== ''): ?>
                        <?php if (isAdminJapanese()): ?>
                            「<strong><?= e($searchQuery); ?></strong>」に一致する商品はありません<?= $selectedCategory ? ('（' . e($selectedCatDisplay) . '）') : ''; ?>。
                        <?php else: ?>
                            No products matched "<strong><?= e($searchQuery); ?></strong>"<?= $selectedCategory ? (' in ' . e($selectedCatDisplay)) : ''; ?>.
                        <?php endif; ?>
                    <?php elseif ($selectedCategory): ?>
                        <?php if (isAdminJapanese()): ?>
                            現在 <strong><?= e($selectedCatDisplay); ?></strong> に登録されている商品はありません。
                        <?php else: ?>
                            No products are currently assigned to <strong><?= e($selectedCatDisplay); ?></strong>.
                        <?php endif; ?>
                    <?php else: ?>
                        <?= e(adminT('No products found in inventory.', '登録されている商品はありません。')); ?>
                    <?php endif; ?>
                </p>
                <div style="display:flex; justify-content:center; gap:10px; flex-wrap:wrap;">
                    <a href="<?= e($addNewUrl); ?>" class="btn btn-primary btn-sm"><?= e(adminT('+ Add New Product', '+ 新商品を追加')); ?></a>
                    <?php if ($selectedCategoryId > 0 || $searchQuery !== ''): ?>
                        <a href="products.php" class="btn btn-secondary btn-sm"><?= e(adminT('View All Products', 'すべての商品を見る')); ?></a>
                    <?php endif; ?>
                </div>
            </div>
        <?php else: ?>
        <div style="overflow-x:auto;">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th><?= e(adminT('Dessert', '商品名')); ?></th>
                        <th><?= e(adminT('Category', 'カテゴリー')); ?></th>
                        <th><?= e(adminT('Price (JPY)', '価格（円）')); ?></th>
                        <th><?= e(adminT('Stock', '在庫')); ?></th>
                        <th><?= e(adminT('Status', '販売状態')); ?></th>
                        <th><?= e(adminT('Popular', '人気掲載')); ?></th>
                        <th><?= e(adminT('AI Tags', 'AIタグ')); ?></th>
                        <th><?= e(adminT('Actions', '操作')); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($allProducts as $p): ?>
                        <tr>
                            <td>
                                <div style="display:flex; align-items:center; gap:12px;">
                                    <img src="../uploads/products/<?= e($p['image']); ?>" style="width:48px; height:48px; border-radius:6px; object-fit:cover;" onerror="this.src='../assets/images/logo_banner.jpg'">
                                    <div>
                                        <strong><?= e(isAdminJapanese() ? $p['name_ja'] : $p['name_en']); ?></strong>
                                        <div style="font-size:0.8rem; color:var(--color-secondary-text);"><?= e(isAdminJapanese() ? $p['name_en'] : $p['name_ja']); ?></div>
                                    </div>
                                </div>
                            </td>
                            <td><?= e(adminLocalizedName($p, 'category_name', 'category_name_ja')); ?></td>
                            <td style="font-weight:700; color:var(--color-deep-plum);">
                                <?php $admPricing = getProductPricing($p); ?>
                                <?php if ($admPricing['is_on_sale']): ?>
                                    <del style="font-size:0.78rem; color:#888; font-weight:400;"><?= formatPrice($admPricing['original_price']); ?></del>
                                    <span style="color:#D6336C;"><?= formatPrice($admPricing['current_price']); ?></span>
                                    <div><span class="badge badge-discount" style="font-size:0.65rem;"><?= e(adminT('SALE', 'セール')); ?> -<?= $admPricing['sale_discount_percent']; ?>%</span></div>
                                <?php else: ?>
                                    <?= formatPrice($admPricing['current_price']); ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?= $p['stock'] <= 5 ? 'badge-limited' : 'badge-available'; ?>">
                                    <?= e(adminT($p['stock'] . ' units', $p['stock'] . '個')); ?>
                                </span>
                            </td>
                            <td><?= renderAdminAvailabilityBadge($p['availability']); ?></td>
                            <td><?= $p['is_popular'] ? e(adminT('Yes', '掲載中')) : '<span style="color:#aaa;">' . e(adminT('No', 'なし')) . '</span>'; ?></td>
                            <td>
                                <span style="font-size:0.75rem; color:var(--color-secondary-text); max-width:140px; display:inline-block; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="<?= e($p['tags']); ?>">
                                    <?= e($p['tags']); ?>
                                </span>
                            </td>
                            <td>
                                <div style="display:flex; gap:6px;">
                                    <a href="products.php?action=edit&id=<?= $p['id']; ?>" class="btn btn-secondary btn-sm" style="padding:4px 8px; font-size:0.75rem;"><?= e(adminT('Edit', '編集')); ?></a>
                                    <a href="products.php?action=delete&id=<?= $p['id']; ?>&csrf_token=<?= getCsrfToken(); ?><?= $selectedCategoryId > 0 ? '&category=' . $selectedCategoryId : ''; ?>" 
                                    class="btn btn-secondary btn-sm" 
                                    style="padding:4px 8px; font-size:0.75rem; color:var(--color-danger);"
                                    onclick="return confirm('<?= e(adminT('Are you sure you want to delete this dessert?', 'この商品を削除してもよろしいですか？')); ?>');"><?= e(adminT('Delete', '削除')); ?></a>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="prod-pagination">
                <div style="font-size:0.82rem; color:var(--color-secondary-text);">
                    <?php if (isAdminJapanese()): ?>
                        全 <strong><?= $totalPages; ?></strong> ページ中 <strong><?= $currentPage; ?></strong> ページ目
                    <?php else: ?>
                        Page <strong><?= $currentPage; ?></strong> of <strong><?= $totalPages; ?></strong>
                    <?php endif; ?>
                </div>
                <div class="prod-page-links">
                    <a href="<?= e($buildListUrl($selectedCategoryId, $searchQuery, max(1, $currentPage - 1))); ?>"
                       class="prod-page-btn <?= $currentPage <= 1 ? 'disabled' : ''; ?>">&larr; <?= e(adminT('Prev', '前へ')); ?></a>
                    <?php for ($pg = 1; $pg <= $totalPages; $pg++): ?>
                        <a href="<?= e($buildListUrl($selectedCategoryId, $searchQuery, $pg)); ?>"
                           class="prod-page-btn <?= $pg === $currentPage ? 'active' : ''; ?>"><?= $pg; ?></a>
                    <?php endfor; ?>
                    <a href="<?= e($buildListUrl($selectedCategoryId, $searchQuery, min($totalPages, $currentPage + 1))); ?>"
                       class="prod-page-btn <?= $currentPage >= $totalPages ? 'disabled' : ''; ?>"><?= e(adminT('Next', '次へ')); ?> &rarr;</a>
                </div>
            </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
<?php endif; ?>


<?php require_once __DIR__ . '/footer.php'; ?>
