<?php
/**
 * Sweet Choice - Admin Categories Management (CRUD)
 */

require_once __DIR__ . '/lang.php';
$adminTitle = adminT('Manage Categories', 'カテゴリー管理');
require_once __DIR__ . '/header.php';

$action = $_GET['action'] ?? 'list';
$catId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : 0;
$errors = [];

// Handle Delete
if ($action === 'delete' && $catId > 0) {
    if (verifyCsrfToken($_GET['csrf_token'] ?? '')) {
        // Check if any products are in this category
        $count = $pdo->prepare("SELECT COUNT(*) FROM products WHERE category_id = ?");
        $count->execute([$catId]);
        if ($count->fetchColumn() > 0) {
            setFlash('danger', adminT(
                'Cannot delete category: existing desserts are assigned to it.',
                'このカテゴリーには商品が割り当てられているため削除できません。'
            ));
        } else {
            $del = $pdo->prepare("DELETE FROM categories WHERE id = ?");
            $del->execute([$catId]);
            setFlash('success', adminT(
                "Category #{$catId} deleted.",
                "カテゴリー #{$catId} を削除しました。"
            ));
        }
    }
    header("Location: categories.php");
    exit;
}

// Handle Form POST (Create or Update)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($action === 'new' || $action === 'edit')) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errors[] = adminT('Session expired.', 'セッションの有効期限が切れました。');
    } else {
        $nameEn = trim($_POST['name_en'] ?? '');
        $nameJa = trim($_POST['name_ja'] ?? '');
        $slug = trim($_POST['slug'] ?? '');
        $descEn = trim($_POST['description_en'] ?? '');
        $descJa = trim($_POST['description_ja'] ?? '');
        $sortOrder = (int)($_POST['sort_order'] ?? 0);
        $isActive = !empty($_POST['is_active']) ? 1 : 0;

        if (empty($slug)) {
            $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $nameEn));
        }

        if (empty($nameEn) || empty($nameJa)) {
            $errors[] = adminT(
                'English and Japanese category names are required.',
                'カテゴリー名（英語・日本語）の両方を入力してください。'
            );
        }

        // Image upload handling
        $imageName = $_POST['existing_image'] ?? 'cat_cakes.jpg';
        if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
            $uploadRes = handleImageUpload($_FILES['image'], __DIR__ . '/../uploads/products/', 'cat_');
            if ($uploadRes['success']) {
                $imageName = $uploadRes['filename'];
            } else {
                $errors[] = $uploadRes['error'];
            }
        }

        if (empty($errors)) {
            if ($action === 'new') {
                $ins = $pdo->prepare("INSERT INTO categories (name_en, name_ja, slug, description_en, description_ja, image, sort_order, is_active, created_at)
                                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
                $ins->execute([$nameEn, $nameJa, $slug, $descEn, $descJa, $imageName, $sortOrder, $isActive]);
                setFlash('success', adminT(
                    "Category '{$nameEn}' created successfully.",
                    "カテゴリー「{$nameJa}」を作成しました。"
                ));
            } else {
                $upd = $pdo->prepare("UPDATE categories SET name_en = ?, name_ja = ?, slug = ?, description_en = ?, description_ja = ?, image = ?, sort_order = ?, is_active = ?, updated_at = NOW() WHERE id = ?");
                $upd->execute([$nameEn, $nameJa, $slug, $descEn, $descJa, $imageName, $sortOrder, $isActive, $catId]);
                setFlash('success', adminT(
                    "Category '{$nameEn}' updated.",
                    "カテゴリー「{$nameJa}」を更新しました。"
                ));
            }
            header("Location: categories.php");
            exit;
        }
    }
}

// Prepare Edit Data
$category = ['id' => 0, 'name_en' => '', 'name_ja' => '', 'slug' => '', 'description_en' => '', 'description_ja' => '', 'sort_order' => 0, 'is_active' => 1, 'image' => ''];
if ($action === 'edit' && $catId > 0) {
    $stmt = $pdo->prepare("SELECT * FROM categories WHERE id = ?");
    $stmt->execute([$catId]);
    $c = $stmt->fetch();
    if ($c) $category = $c;
}

$allCategories = $pdo->query("SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id) AS product_count 
                             FROM categories c ORDER BY c.sort_order ASC, c.id ASC")->fetchAll();
?>

<?php if ($action === 'new' || $action === 'edit'): ?>
    <div class="admin-card" style="max-width:700px; margin:0 auto;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px;">
            <h2 style="font-size:1.3rem;">
                <?= e($action === 'new'
                    ? adminT('Add Category', 'カテゴリーを追加')
                    : adminT('Edit Category #' . $category['id'], 'カテゴリーを編集 #' . $category['id'])); ?>
            </h2>
            <a href="categories.php" class="btn btn-secondary btn-sm">&larr; <?= e(adminT('Back to Categories', 'カテゴリー一覧に戻る')); ?></a>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger"><?= implode('<br>', array_map('htmlspecialchars', $errors)); ?></div>
        <?php endif; ?>

        <form action="categories.php?action=<?= $action; ?>&id=<?= $catId; ?>" method="POST" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">
            <input type="hidden" name="existing_image" value="<?= e($category['image']); ?>">

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label"><?= e(adminT('Category Name (English)', 'カテゴリー名（英語）')); ?> *</label>
                    <input type="text" name="name_en" class="form-control" required value="<?= e($category['name_en']); ?>" placeholder="Cakes">
                </div>
                <div class="form-group">
                    <label class="form-label"><?= e(adminT('Category Name (Japanese)', 'カテゴリー名（日本語）')); ?> *</label>
                    <input type="text" name="name_ja" class="form-control" required value="<?= e($category['name_ja']); ?>" placeholder="ケーキ">
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label"><?= e(adminT('URL Slug', 'URLスラッグ')); ?></label>
                    <input type="text" name="slug" class="form-control" value="<?= e($category['slug']); ?>" placeholder="cakes">
                </div>
                <div class="form-group">
                    <label class="form-label"><?= e(adminT('Sort Order (0-99)', '表示順（0〜99）')); ?></label>
                    <input type="number" name="sort_order" class="form-control" value="<?= $category['sort_order']; ?>">
                </div>
            </div>

            <div class="form-group">
                <label class="form-label"><?= e(adminT('Description (English)', '説明文（英語）')); ?></label>
                <textarea name="description_en" rows="2" class="form-control"><?= e($category['description_en']); ?></textarea>
            </div>

            <div class="form-group">
                <label class="form-label"><?= e(adminT('Description (Japanese)', '説明文（日本語）')); ?></label>
                <textarea name="description_ja" rows="2" class="form-control"><?= e($category['description_ja']); ?></textarea>
            </div>

            <div class="form-group">
                <label class="form-label"><?= e(adminT('Cover Image', 'カバー画像')); ?></label>
                <input type="file" name="image" class="form-control" accept="image/*">
                <?php if ($category['image']): ?>
                    <div style="margin-top:8px; display:flex; align-items:center; gap:10px;">
                        <img src="../uploads/products/<?= e($category['image']); ?>" style="width:60px; height:60px; border-radius:6px; object-fit:cover;" onerror="this.src='../assets/images/logo_banner.jpg'">
                        <span style="font-size:0.85rem; color:var(--color-secondary-text);"><?= e(adminT('Current:', '現在の画像:')); ?> <?= e($category['image']); ?></span>
                    </div>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label style="cursor:pointer; display:flex; align-items:center; gap:8px;">
                    <input type="checkbox" name="is_active" value="1" <?= $category['is_active'] ? 'checked' : ''; ?>>
                    <strong><?= e(adminT('Active (Visible on public menu)', '公開中（メニューに表示する）')); ?></strong>
                </label>
            </div>

            <button type="submit" class="btn btn-primary btn-lg"><?= e(adminT('Save Category', 'カテゴリーを保存')); ?></button>
        </form>
    </div>

<?php else: ?>
    <div class="admin-card">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px;">
            <div>
                <h2 style="font-size:1.4rem;"><?= e(adminT('Confection Categories', 'スイーツカテゴリー一覧')); ?> (<?= count($allCategories); ?>)</h2>
                <p style="font-size:0.85rem; color:var(--color-secondary-text);"><?= e(adminT('Organize your shop menu into collections.', '店舗メニューのカテゴリー構成を管理します。')); ?></p>
            </div>
            <a href="categories.php?action=new" class="btn btn-primary"><?= e(adminT('+ Add New Category', '+ 新カテゴリーを追加')); ?></a>
        </div>

        <table class="admin-table">
            <thead>
                <tr>
                    <th><?= e(adminT('Order', '表示順')); ?></th>
                    <th><?= e(adminT('Image', '画像')); ?></th>
                    <th><?= e(adminT('Name (EN / JA)', 'カテゴリー名（英 / 日）')); ?></th>
                    <th><?= e(adminT('Slug', 'スラッグ')); ?></th>
                    <th><?= e(adminT('Products Count', '商品数')); ?></th>
                    <th><?= e(adminT('Status', 'ステータス')); ?></th>
                    <th><?= e(adminT('Actions', '操作')); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($allCategories as $c): ?>
                    <tr>
                        <td><strong>#<?= $c['sort_order']; ?></strong></td>
                        <td>
                            <img src="../uploads/products/<?= e($c['image']); ?>" style="width:40px; height:40px; border-radius:6px; object-fit:cover;" onerror="this.src='../assets/images/logo_banner.jpg'">
                        </td>
                        <td>
                            <strong><?= e(isAdminJapanese() ? $c['name_ja'] : $c['name_en']); ?></strong>
                            <div style="font-size:0.8rem; color:var(--color-secondary-text);"><?= e(isAdminJapanese() ? $c['name_en'] : $c['name_ja']); ?></div>
                        </td>
                        <td><code><?= e($c['slug']); ?></code></td>
                        <td>
                            <span class="badge badge-available"><?= e(adminT($c['product_count'] . ' desserts', $c['product_count'] . '件')); ?></span>
                        </td>
                        <td>
                            <span class="badge <?= $c['is_active'] ? 'badge-available' : 'badge-sold-out'; ?>">
                                <?= e($c['is_active'] ? adminT('Active', '公開中') : adminT('Hidden', '非公開')); ?>
                            </span>
                        </td>
                        <td>
                            <div style="display:flex; gap:6px;">
                                <a href="categories.php?action=edit&id=<?= $c['id']; ?>" class="btn btn-secondary btn-sm" style="padding:4px 8px; font-size:0.75rem;"><?= e(adminT('Edit', '編集')); ?></a>
                                <a href="categories.php?action=delete&id=<?= $c['id']; ?>&csrf_token=<?= getCsrfToken(); ?>" 
                                   class="btn btn-secondary btn-sm" 
                                   style="padding:4px 8px; font-size:0.75rem; color:var(--color-danger);"
                                   onclick="return confirm('<?= e(adminT('Delete this category?', 'このカテゴリーを削除しますか？')); ?>');"><?= e(adminT('Delete', '削除')); ?></a>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/footer.php'; ?>
