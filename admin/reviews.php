<?php
/**
 * Sweet Choice - Admin Reviews Management
 */

require_once __DIR__ . '/lang.php';
$adminTitle = adminT('Manage Reviews', 'レビュー管理');
require_once __DIR__ . '/header.php';

// Handle Actions (Approve, Unapprove, Delete)
if (isset($_GET['action'])) {
    $revId = (int)($_GET['id'] ?? 0);
    if (verifyCsrfToken($_GET['csrf_token'] ?? '') && $revId > 0) {
        if ($_GET['action'] === 'approve') {
            $upd = $pdo->prepare("UPDATE reviews SET is_approved = 1 WHERE id = ?");
            $upd->execute([$revId]);
            setFlash('success', adminT("Review #{$revId} approved.", "レビュー #{$revId} を承認しました。"));
        } elseif ($_GET['action'] === 'unapprove') {
            $upd = $pdo->prepare("UPDATE reviews SET is_approved = 0 WHERE id = ?");
            $upd->execute([$revId]);
            setFlash('info', adminT("Review #{$revId} hidden.", "レビュー #{$revId} を非表示にしました。"));
        } elseif ($_GET['action'] === 'delete') {
            $del = $pdo->prepare("DELETE FROM reviews WHERE id = ?");
            $del->execute([$revId]);
            setFlash('success', adminT("Review #{$revId} deleted.", "レビュー #{$revId} を削除しました。"));
        }
    }
    header("Location: reviews.php");
    exit;
}

$reviews = $pdo->query("SELECT r.*, p.name_en AS product_name, p.name_ja AS product_name_ja, u.name AS user_name, u.email AS user_email 
                        FROM reviews r 
                        JOIN products p ON r.product_id = p.id 
                        JOIN users u ON r.user_id = u.id 
                        ORDER BY r.id DESC")->fetchAll();
?>

<div class="admin-card">
    <div style="margin-bottom:20px;">
        <h2 style="font-size:1.4rem;"><?= e(adminT('Customer Reviews & Testimonials', 'お客様レビュー管理')); ?> (<?= count($reviews); ?>)</h2>
        <p style="font-size:0.85rem; color:var(--color-secondary-text);"><?= e(adminT('Moderate customer reviews on dessert products.', '各商品に投稿されたお客様のレビューを承認・非表示・削除できます。')); ?></p>
    </div>

    <table class="admin-table">
        <thead>
            <tr>
                <th><?= e(adminT('ID', 'ID')); ?></th>
                <th><?= e(adminT('Dessert', '対象商品')); ?></th>
                <th><?= e(adminT('Customer', 'お客様')); ?></th>
                <th><?= e(adminT('Rating', '評価')); ?></th>
                <th><?= e(adminT('Review Comment', 'レビュー内容')); ?></th>
                <th><?= e(adminT('Date', '投稿日')); ?></th>
                <th><?= e(adminT('Status', 'ステータス')); ?></th>
                <th><?= e(adminT('Actions', '操作')); ?></th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($reviews)): ?>
                <tr><td colspan="8" style="text-align:center; color:var(--color-secondary-text);"><?= e(adminT('No reviews submitted yet.', 'まだレビューは投稿されていません。')); ?></td></tr>
            <?php else: ?>
                <?php foreach ($reviews as $rev): ?>
                    <tr>
                        <td>#<?= $rev['id']; ?></td>
                        <td><strong><a href="../public/product.php?id=<?= $rev['product_id']; ?>" target="_blank"><?= e(adminLocalizedName($rev, 'product_name', 'product_name_ja')); ?></a></strong></td>
                        <td>
                            <div><?= e($rev['user_name']); ?></div>
                            <div style="font-size:0.75rem; color:var(--color-secondary-text);"><?= e($rev['user_email']); ?></div>
                        </td>
                        <td><?= renderStars((float)$rev['rating']); ?></td>
                        <td style="max-width:320px;">
                            <div style="font-size:0.88rem; line-height:1.5;"><?= nl2br(e($rev['comment'])); ?></div>
                        </td>
                        <td><?= date('Y/m/d', strtotime($rev['created_at'])); ?></td>
                        <td>
                            <span class="badge <?= $rev['is_approved'] ? 'badge-available' : 'badge-sold-out'; ?>">
                                <?= e($rev['is_approved'] ? adminT('Approved', '承認済み') : adminT('Pending', '承認待ち')); ?>
                            </span>
                        </td>
                        <td>
                            <div style="display:flex; gap:6px;">
                                <?php if ($rev['is_approved']): ?>
                                    <a href="reviews.php?action=unapprove&id=<?= $rev['id']; ?>&csrf_token=<?= getCsrfToken(); ?>" class="btn btn-secondary btn-sm" style="padding:4px 8px; font-size:0.75rem;"><?= e(adminT('Hide', '非表示')); ?></a>
                                <?php else: ?>
                                    <a href="reviews.php?action=approve&id=<?= $rev['id']; ?>&csrf_token=<?= getCsrfToken(); ?>" class="btn btn-primary btn-sm" style="padding:4px 8px; font-size:0.75rem;"><?= e(adminT('Approve', '承認')); ?></a>
                                <?php endif; ?>
                                <a href="reviews.php?action=delete&id=<?= $rev['id']; ?>&csrf_token=<?= getCsrfToken(); ?>" 
                                class="btn btn-secondary btn-sm" 
                                style="padding:4px 8px; font-size:0.75rem; color:var(--color-danger);"
                                onclick="return confirm('<?= e(adminT('Delete this review?', 'このレビューを削除しますか？')); ?>');"><?= e(adminT('Delete', '削除')); ?></a>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
