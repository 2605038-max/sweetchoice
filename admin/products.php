<?php
/**
 * Sweet Choice - Admin Products Management (CRUD)
 * Create, Read, Update, Delete desserts with ingredients, allergies, customizations, stock, and secure image upload.
 */


$adminTitle = 'Manage Desserts';
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../includes/tags.php';


$action = $_GET['action'] ?? 'list';
$productId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : 0;
$categories = $pdo->query("SELECT * FROM categories WHERE is_active = 1 ORDER BY sort_order ASC, id ASC")->fetchAll();


$errors = [];


// Handle Product Deletion
if ($action === 'delete' && $productId > 0) {
    if (verifyCsrfToken($_GET['csrf_token'] ?? '')) {
        $del = $pdo->prepare("DELETE FROM products WHERE id = ?");
        $del->execute([$productId]);
        setFlash('success', "Dessert #{$productId} was deleted.");
    } else {
        setFlash('danger', "Invalid CSRF token.");
    }
    header("Location: products.php");
    exit;
}


// Handle Product Create / Update Form POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($action === 'new' || $action === 'edit')) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Session token expired. Please try again.';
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
            $errors[] = 'Please fill in English Name, Japanese Name, Category, and valid JPY Price.';
        }

        if ($isSpecialOffer && ($salePrice === null || $salePrice <= 0 || $salePrice >= $price)) {
            $errors[] = 'Special Offer Sale Price must be greater than ¥0 and lower than the Original Price.';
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
                    setFlash('success', "New dessert '{$nameEn}' added successfully!");
                } else {
                    $upd = $pdo->prepare("UPDATE products SET 
                        category_id = ?, name_en = ?, name_ja = ?, slug = ?, description_en = ?, description_ja = ?, 
                        price = ?, sale_price = ?, is_special_offer = ?, sale_starts_at = ?, sale_ends_at = ?, image = ?, stock = ?, availability = ?, is_popular = ?, tags = ?, updated_at = NOW() 
                        WHERE id = ?");
                    $upd->execute([$categoryId, $nameEn, $nameJa, $slug, $descEn, $descJa, $price, $salePrice, $isSpecialOffer, $saleStartsAt, $saleEndsAt, $imageFilename, $stock, $availability, $isPopular, $tags, $productId]);
                    setFlash('success', "Dessert '{$nameEn}' updated successfully!");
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
            $errors[] = 'Database error: ' . $e->getMessage();
        }
    }
}
}


// Prepare Data for Edit Mode
$product = [
    'id' => 0, 'category_id' => 1, 'name_en' => '', 'name_ja' => '', 'slug' => '',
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


// Fetch list of all products for 'list' view
$allProducts = $pdo->query("SELECT p.*, c.name_en AS category_name 
                        FROM products p 
                        JOIN categories c ON p.category_id = c.id 
                        ORDER BY p.id DESC")->fetchAll();
?>


<?php if ($action === 'new' || $action === 'edit'): ?>
    <!-- Form View -->
    <div class="admin-card" style="max-width:960px; margin:0 auto;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px; padding-bottom:12px; border-bottom:1px solid var(--color-border);">
            <h2 style="font-size:1.4rem;"><?= $action === 'new' ? ' Add New Dessert' : 'Edit Dessert #' . $product['id']; ?></h2>
            <a href="products.php" class="btn btn-secondary btn-sm">&larr; Back to Products</a>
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
                    <label class="form-label">Category *</label>
                    <select name="category_id" class="form-control" required>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= $cat['id']; ?>" <?= (int)$product['category_id'] === (int)$cat['id'] ? 'selected' : ''; ?>>
                                <?= e($cat['name_en']); ?> (<?= e($cat['name_ja']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Original Price (Japanese Yen ¥ / JPY) *</label>
                    <input type="number" name="price" class="form-control" required min="0" step="10" value="<?= $product['price']; ?>" placeholder="680">
                </div>
            </div>

            <!-- Individual Special Offer Pricing (Synchronized across ALL pages) -->
            <div style="background:#FFF8FA; border:1px solid var(--color-dusty-rose-border); border-radius:var(--radius-sm); padding:16px; margin-bottom:18px;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
                    <label style="cursor:pointer; display:flex; align-items:center; gap:8px; margin:0;">
                        <input type="checkbox" name="is_special_offer" value="1" <?= !empty($product['is_special_offer']) ? 'checked' : ''; ?>>
                        <strong>Activate Individual Special Offer Sale Price</strong>
                    </label>
                    <span style="font-size:0.78rem; color:var(--color-secondary-text);">Synchronized automatically across Special Offers, Categories, Search, Cart &amp; Checkout.</span>
                </div>
                <div class="form-row">
                    <div class="form-group" style="margin-bottom:0;">
                        <label class="form-label">Sale Price (JPY, must be &lt; Original Price)</label>
                        <input type="number" name="sale_price" class="form-control" min="0" step="10" value="<?= e($product['sale_price'] !== null ? (string)$product['sale_price'] : ''); ?>" placeholder="e.g. 550">
                    </div>
                    <div class="form-group" style="margin-bottom:0;">
                        <label class="form-label">Sale End Date &amp; Time (Optional — auto-restores original price after expiry)</label>
                        <input type="datetime-local" name="sale_ends_at" class="form-control" value="<?= !empty($product['sale_ends_at']) ? date('Y-m-d\TH:i', strtotime($product['sale_ends_at'])) : ''; ?>">
                    </div>
                </div>
            </div>


            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">Product Name (English) *</label>
                    <input type="text" name="name_en" class="form-control" required value="<?= e($product['name_en']); ?>" placeholder="Strawberry Shortcake">
                </div>
                <div class="form-group">
                    <label class="form-label">Product Name (Japanese) *</label>
                    <input type="text" name="name_ja" class="form-control" required value="<?= e($product['name_ja']); ?>" placeholder="極上いちごのショートケーキ">
                </div>
            </div>


            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">Stock Quantity *</label>
                    <input type="number" name="stock" class="form-control" required min="0" value="<?= $product['stock']; ?>">
                </div>
                <div class="form-group">
                    <label class="form-label">Availability Status *</label>
                    <select name="availability" class="form-control">
                        <option value="available" <?= $product['availability'] === 'available' ? 'selected' : ''; ?>>Available</option>
                        <option value="limited" <?= $product['availability'] === 'limited' ? 'selected' : ''; ?>>Limited Stock</option>
                        <option value="sold_out" <?= $product['availability'] === 'sold_out' ? 'selected' : ''; ?>>Sold Out</option>
                    </select>
                </div>
            </div>


            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">Description (English)</label>
                    <textarea name="description_en" rows="3" class="form-control"><?= e($product['description_en']); ?></textarea>
                </div>
                <div class="form-group">
                    <label class="form-label">Description (Japanese)</label>
                    <textarea name="description_ja" rows="3" class="form-control"><?= e($product['description_ja']); ?></textarea>
                </div>
            </div>


            <div class="form-group">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:8px;">
                    <label class="form-label" style="margin-bottom:0;">AI Sommelier Recommendation Tags</label>
                    <button type="button" id="open-add-tag-btn" class="btn btn-secondary btn-sm" style="padding:5px 12px; font-size:0.8rem;">
                        + Add New Tag
                    </button>
                </div>

                <!-- Inline "+ Add New Tag" collapsible panel -->
                <div id="inline-add-tag-panel" style="display:none; background:#FAF5F5; border:1px solid var(--color-border); border-radius:10px; padding:14px; margin-bottom:14px;">
                    <div style="font-size:0.84rem; font-weight:600; color:var(--color-deep-plum); margin-bottom:10px;">
                        Create New Bilingual Tag <span style="font-weight:400; color:var(--color-secondary-text);">(saved as OFF on homepage by default)</span>
                    </div>
                    <div style="display:grid; grid-template-columns:1fr 1fr 160px auto; gap:10px; align-items:end;">
                        <div>
                            <label style="font-size:0.78rem; display:block; margin-bottom:4px;">English Name *</label>
                            <input type="text" id="new-tag-en" class="form-control" placeholder="e.g. Matcha">
                        </div>
                        <div>
                            <label style="font-size:0.78rem; display:block; margin-bottom:4px;">Japanese Name (日本語)</label>
                            <input type="text" id="new-tag-ja" class="form-control" placeholder="e.g. 抹茶">
                        </div>
                        <div>
                            <label style="font-size:0.78rem; display:block; margin-bottom:4px;">Category</label>
                            <select id="new-tag-cat" class="form-control">
                                <option value="flavor">Flavor (Step 2)</option>
                                <option value="feeling">Feeling (Step 1)</option>
                            </select>
                        </div>
                        <div style="display:flex; gap:6px;">
                            <button type="button" id="save-new-tag-btn" class="btn btn-primary btn-sm">Add</button>
                            <button type="button" id="cancel-new-tag-btn" class="btn btn-secondary btn-sm">Cancel</button>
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
                    'feeling'    => 'Feeling (Step 1)',
                    'flavor'     => 'Flavor (Step 2)',
                    'unassigned' => 'Other / Unassigned',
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
                    Click pills to assign Feeling &amp; Flavor tags. Manage homepage visibility and merge duplicates on the <a href="tags.php" style="color:var(--color-accent-rose); text-decoration:underline;">Tags page</a>.
                </div>
            </div>

            <script>
            (function() {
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
                            feedback.textContent = 'Please enter an English tag name.';
                            return;
                        }
                        saveBtn.disabled = true;
                        feedback.style.color = '#6F595C';
                        feedback.textContent = 'Saving tag...';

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
                                feedback.textContent = data.existed ? 'Existing tag selected!' : 'Tag created (OFF by default) & selected!';
                            } else {
                                feedback.style.color = '#A93B4B';
                                feedback.textContent = data.error || 'Could not create tag.';
                            }
                        } catch (err) {
                            feedback.style.color = '#A93B4B';
                            feedback.textContent = 'Network error creating tag.';
                        } finally {
                            saveBtn.disabled = false;
                        }
                    });
                }
            })();
            </script>


            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">Dessert Image (Upload File)</label>
                    <input type="file" name="image" class="form-control" accept="image/*">
                    <?php if (!empty($product['image'])): ?>
                        <div style="margin-top:8px; display:flex; align-items:center; gap:10px;">
                            <img src="../uploads/products/<?= e($product['image']); ?>" style="width:60px; height:60px; border-radius:6px; object-fit:cover;">
                            <span style="font-size:0.8rem; color:var(--color-secondary-text);">Current: <?= e($product['image']); ?></span>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="form-group" style="display:flex; align-items:center; gap:10px; margin-top:28px;">
                    <label style="cursor:pointer; display:flex; align-items:center; gap:8px;">
                        <input type="checkbox" name="is_popular" value="1" <?= !empty($product['is_popular']) ? 'checked' : ''; ?>>
                        <strong>Feature in Popular Items Section on Home Page</strong>
                    </label>
                </div>
            </div>


            <hr style="margin:24px 0; border:none; border-top:1px solid var(--color-border);">


            <!-- Associated Ingredients -->
            <div class="form-group">
                <label class="form-label">Ingredients (Format: <code>English|Japanese</code> per line)</label>
                <textarea name="ingredients" rows="3" class="form-control" placeholder="Hokkaido Fresh Cream|北海道産生クリーム&#10;Organic Wheat Flour|国産小麦粉"><?= e($ingredientsText); ?></textarea>
            </div>


            <!-- Associated Allergies -->
            <div class="form-group">
                <label class="form-label">Allergies (Format: <code>English|Japanese</code> per line)</label>
                <textarea name="allergies" rows="2" class="form-control" placeholder="Milk|乳&#10;Eggs|卵&#10;Wheat|小麦"><?= e($allergiesText); ?></textarea>
            </div>


            <!-- Associated Customizations -->
            <div class="form-group">
                <label class="form-label"> Customization Options (Format: <code>GroupEn|GroupJa|OptionEn|OptionJa|PriceExtraJPY|isDefault(1/0)</code> per line)</label>
                <textarea name="customizations" rows="4" class="form-control" placeholder="Size|サイズ|Petite (4-inch)|プチ (4号)|0|1&#10;Size|サイズ|Classic Medium (6-inch)|ミディアム (6号)|800|0&#10;Message Plaque|メッセージプレート|Happy Birthday|Happy Birthday|150|0"><?= e($customizationsText); ?></textarea>
            </div>


            <div style="margin-top:24px; display:flex; gap:14px;">
                <button type="submit" class="btn btn-primary btn-lg">Save Dessert</button>
                <a href="products.php" class="btn btn-secondary btn-lg">Cancel</a>
            </div>
        </form>
    </div>


<?php else: ?>
    <!-- Products List View -->
    <div class="admin-card">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px;">
            <div>
                <h2 style="font-size:1.4rem;">Desserts Inventory (<?= count($allProducts); ?>)</h2>
                <p style="font-size:0.85rem; color:var(--color-secondary-text);">Manage artisan confections, stock levels, JPY pricing, and AI recommendation tags.</p>
            </div>
            <a href="products.php?action=new" class="btn btn-primary">+ Add New Dessert</a>
        </div>


        <div style="overflow-x:auto;">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>Dessert</th>
                        <th>Category</th>
                        <th>Price (JPY)</th>
                        <th>Stock</th>
                        <th>Status</th>
                        <th>Popular</th>
                        <th>AI Tags</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($allProducts as $p): ?>
                        <tr>
                            <td>
                                <div style="display:flex; align-items:center; gap:12px;">
                                    <img src="../uploads/products/<?= e($p['image']); ?>" style="width:48px; height:48px; border-radius:6px; object-fit:cover;" onerror="this.src='../assets/images/logo_banner.jpg'">
                                    <div>
                                        <strong><?= e($p['name_en']); ?></strong>
                                        <div style="font-size:0.8rem; color:var(--color-secondary-text);"><?= e($p['name_ja']); ?></div>
                                    </div>
                                </div>
                            </td>
                            <td><?= e($p['category_name']); ?></td>
                            <td style="font-weight:700; color:var(--color-deep-plum);">
                                <?php $admPricing = getProductPricing($p); ?>
                                <?php if ($admPricing['is_on_sale']): ?>
                                    <del style="font-size:0.78rem; color:#888; font-weight:400;"><?= formatPrice($admPricing['original_price']); ?></del>
                                    <span style="color:#D6336C;"><?= formatPrice($admPricing['current_price']); ?></span>
                                    <div><span class="badge badge-discount" style="font-size:0.65rem;">SALE -<?= $admPricing['sale_discount_percent']; ?>%</span></div>
                                <?php else: ?>
                                    <?= formatPrice($admPricing['current_price']); ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?= $p['stock'] <= 5 ? 'badge-limited' : 'badge-available'; ?>">
                                    <?= $p['stock']; ?> units
                                </span>
                            </td>
                            <td><?= renderAvailabilityBadge($p['availability']); ?></td>
                            <td><?= $p['is_popular'] ? 'Yes' : '<span style="color:#aaa;">No</span>'; ?></td>
                            <td>
                                <span style="font-size:0.75rem; color:var(--color-secondary-text); max-width:140px; display:inline-block; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="<?= e($p['tags']); ?>">
                                    <?= e($p['tags']); ?>
                                </span>
                            </td>
                            <td>
                                <div style="display:flex; gap:6px;">
                                    <a href="products.php?action=edit&id=<?= $p['id']; ?>" class="btn btn-secondary btn-sm" style="padding:4px 8px; font-size:0.75rem;">Edit</a>
                                    <a href="products.php?action=delete&id=<?= $p['id']; ?>&csrf_token=<?= getCsrfToken(); ?>" 
                                    class="btn btn-secondary btn-sm" 
                                    style="padding:4px 8px; font-size:0.75rem; color:var(--color-danger);"
                                    onclick="return confirm('Are you sure you want to delete this dessert?');">Delete</a>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>


<?php require_once __DIR__ . '/footer.php'; ?>