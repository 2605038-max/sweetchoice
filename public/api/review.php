<?php
/**
 * Sweet Choice - Customer Review Submission, Edit & Delete Handler
 *
 * Actions (POST + CSRF + logged-in customer required):
 *   - create (default): Create one review per customer per product (prevents duplicates).
 *   - update: Edit the logged-in customer's own existing review.
 *   - delete: Delete the logged-in customer's own existing review.
 */

require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/language.php';
require_once __DIR__ . '/../../includes/auth.php';

$pdo = getDB();

function redirectToProductReviews(int $productId, string $type, string $message): void {
    $_SESSION['review_feedback'] = [
        'type' => $type,
        'message' => $message,
    ];
    setFlash($type, $message);

    if ($productId > 0) {
        header('Location: ../product.php?id=' . $productId . '#reviews-section');
    } else {
        header('Location: ../category.php');
    }
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ../index.php');
    exit;
}

$productId = (int)($_POST['product_id'] ?? 0);
$action = trim((string)($_POST['action'] ?? 'create'));

if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    redirectToProductReviews(
        $productId,
        'danger',
        isJapanese()
            ? 'セキュリティトークンの有効期限が切れました。ページを再読み込みして再度お試しください。'
            : 'Security validation failed. Please refresh the page and try again.'
    );
}

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
if ($userId <= 0) {
    $_SESSION['intended_redirect'] = $productId > 0 ? ('product.php?id=' . $productId . '#reviews-section') : 'category.php';
    setFlash(
        'warning',
        isJapanese()
            ? 'レビューを投稿・編集するにはログインしてください。'
            : 'Please log in to submit or manage a review.'
    );
    header('Location: ../login.php');
    exit;
}

if ($productId <= 0) {
    redirectToProductReviews(
        0,
        'danger',
        isJapanese() ? '対象の商品が見つかりませんでした。' : 'Invalid product.'
    );
}

// Verify product exists
$prodStmt = $pdo->prepare("SELECT id FROM products WHERE id = ? LIMIT 1");
$prodStmt->execute([$productId]);
if (!$prodStmt->fetch()) {
    redirectToProductReviews(
        0,
        'danger',
        isJapanese() ? '対象の商品が見つかりませんでした。' : 'Product not found.'
    );
}

// -----------------------------------------------------------------
// ACTION: delete (logged-in customer's own review only)
// -----------------------------------------------------------------
if ($action === 'delete') {
    $reviewId = (int)($_POST['review_id'] ?? 0);
    if ($reviewId <= 0) {
        redirectToProductReviews(
            $productId,
            'danger',
            isJapanese() ? '削除対象のレビューが見つかりませんでした。' : 'Review not found.'
        );
    }

    $delStmt = $pdo->prepare("DELETE FROM reviews WHERE id = ? AND user_id = ? AND product_id = ?");
    $delStmt->execute([$reviewId, $userId, $productId]);

    if ($delStmt->rowCount() > 0) {
        redirectToProductReviews(
            $productId,
            'success',
            isJapanese() ? 'レビューを削除しました。' : 'Your review has been deleted.'
        );
    }

    redirectToProductReviews(
        $productId,
        'danger',
        isJapanese() ? 'レビューを削除できませんでした。' : 'Could not delete the review.'
    );
}

// -----------------------------------------------------------------
// Validate rating & comment for create / update
// -----------------------------------------------------------------
$ratingRaw = $_POST['rating'] ?? '';
$rating = is_numeric($ratingRaw) ? (int)$ratingRaw : 0;
$comment = trim((string)($_POST['comment'] ?? ''));
$commentLen = mb_strlen($comment, 'UTF-8');

if ($rating < 1 || $rating > 5) {
    redirectToProductReviews(
        $productId,
        'danger',
        isJapanese()
            ? '評価は1〜5の星から選択してください。'
            : 'Please select a star rating between 1 and 5.'
    );
}

if ($commentLen > 1000) {
    redirectToProductReviews(
        $productId,
        'danger',
        isJapanese()
            ? 'レビュー内容は1000文字以内で入力してください。'
            : 'Review comments must be 1000 characters or fewer.'
    );
}

// -----------------------------------------------------------------
// ACTION: update (logged-in customer's own review only)
// -----------------------------------------------------------------
if ($action === 'update') {
    $reviewId = (int)($_POST['review_id'] ?? 0);
    if ($reviewId <= 0) {
        redirectToProductReviews(
            $productId,
            'danger',
            isJapanese() ? '編集対象のレビューが見つかりませんでした。' : 'Review not found.'
        );
    }

    $ownStmt = $pdo->prepare("SELECT id FROM reviews WHERE id = ? AND user_id = ? AND product_id = ? LIMIT 1");
    $ownStmt->execute([$reviewId, $userId, $productId]);
    if (!$ownStmt->fetch()) {
        redirectToProductReviews(
            $productId,
            'danger',
            isJapanese() ? 'ご自身のレビューのみ編集できます。' : 'You can only edit your own review.'
        );
    }

    $updStmt = $pdo->prepare("UPDATE reviews SET rating = ?, comment = ? WHERE id = ? AND user_id = ? AND product_id = ?");
    $updStmt->execute([$rating, $comment, $reviewId, $userId, $productId]);

    redirectToProductReviews(
        $productId,
        'success',
        isJapanese() ? 'レビューを更新しました。' : 'Your review has been updated.'
    );
}

// -----------------------------------------------------------------
// ACTION: create (prevent duplicate reviews per customer & product)
// -----------------------------------------------------------------
$dupStmt = $pdo->prepare("SELECT id FROM reviews WHERE product_id = ? AND user_id = ? LIMIT 1");
$dupStmt->execute([$productId, $userId]);
if ($dupStmt->fetch()) {
    redirectToProductReviews(
        $productId,
        'warning',
        isJapanese()
            ? 'この商品のレビューはすでに投稿済みです。既存のレビューを編集または削除できます。'
            : 'You have already submitted a review for this product. You can edit or delete your existing review below.'
    );
}

// Optional verified purchase lookup (links order_id if customer bought this dessert)
$orderStmt = $pdo->prepare("
    SELECT o.id
    FROM orders o
    JOIN order_items oi ON o.id = oi.order_id
    WHERE o.user_id = ? AND oi.product_id = ? AND o.status IN ('Completed', 'Delivered')
    ORDER BY o.id DESC
    LIMIT 1
");
$orderStmt->execute([$userId, $productId]);
$orderRow = $orderStmt->fetch();
$orderId = $orderRow ? (int)$orderRow['id'] : null;

$insStmt = $pdo->prepare("
    INSERT INTO reviews (product_id, user_id, order_id, rating, comment, is_approved, created_at)
    VALUES (?, ?, ?, ?, ?, 1, NOW())
");
$insStmt->execute([$productId, $userId, $orderId, $rating, $comment]);

redirectToProductReviews(
    $productId,
    'success',
    isJapanese()
        ? 'レビューを投稿しました。ご感想ありがとうございます！'
        : 'Thank you! Your review has been submitted.'
);
