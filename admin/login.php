<?php
/**
 * Sweet Choice - Admin Login Portal
 * Enforces admin-only authentication
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/lang.php';

$pdo = getDB();

if (isAdmin()) {
    header("Location: index.php");
    exit;
}

$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = adminT('Security session expired. Please reload.', 'セキュリティセッションの有効期限が切れました。ページを再読み込みしてください。');
    } else {
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        $res = loginUser($pdo, $email, $password, true);
        if ($res['success']) {
            setFlash('success', adminT('Logged in as Administrator.', '管理者としてログインしました。'));
            header("Location: index.php");
            exit;
        } else {
            $rawError = (string)($res['error'] ?? '');
            if (stripos($rawError, 'Administrator') !== false || mb_strpos($rawError, '管理者') !== false) {
                $error = adminT('Access denied. Administrator privileges required.', 'アクセスが拒否されました。管理者権限が必要です。');
            } else {
                $error = adminT('Invalid email or password.', 'メールアドレスまたはパスワードが正しくありません。');
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="<?= getAdminLang(); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e(adminT('Staff Portal Login | Sweet Choice', 'スタッフ管理ログイン | Sweet Choice')); ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Noto+Sans+JP:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        body {
            font-family: 'Plus Jakarta Sans', 'Noto Sans JP', -apple-system, BlinkMacSystemFont, sans-serif;
        }
    </style>
</head>
<body style="background:#2D2224; min-height:100vh; display:flex; align-items:center; justify-content:center; padding:20px;">

<div style="background:#FFFFFF; border-radius:var(--radius-lg); padding:40px; width:100%; max-width:440px; box-shadow:0 10px 40px rgba(0,0,0,0.3);">
    <div style="display:flex; justify-content:flex-end; margin-bottom:14px;">
        <div style="display:inline-flex; align-items:center; background:#FAF6F7; border:1px solid var(--color-border); border-radius:7px; padding:2px; gap:2px;" role="group" aria-label="<?= e(adminT('Admin Language', '管理画面の言語')); ?>">
            <a href="<?= e(adminLangUrl('en')); ?>" style="padding:4px 10px; border-radius:5px; font-size:0.78rem; font-weight:600; text-decoration:none; <?= !isAdminJapanese() ? 'background:#2D2224; color:#FFFFFF;' : 'color:#5E4A4D;'; ?>">English</a>
            <a href="<?= e(adminLangUrl('ja')); ?>" style="padding:4px 10px; border-radius:5px; font-size:0.78rem; font-weight:600; text-decoration:none; <?= isAdminJapanese() ? 'background:#2D2224; color:#FFFFFF;' : 'color:#5E4A4D;'; ?>">日本語</a>
        </div>
    </div>

    <div style="text-align:center; margin-bottom:26px;">
        <h1 style="font-size:1.8rem; color:#2D2224;"><?= e(adminT('Staff & Admin Portal', 'スタッフ・管理者ポータル')); ?></h1>
        <p style="font-size:0.88rem; color:var(--color-secondary-text);"><?= e(adminT('Sweet Choice Boutique Management', 'Sweet Choice 銀座ブティック管理システム')); ?></p>
    </div>

    <?php foreach (getFlashes() as $flash): ?>
        <div class="alert alert-<?= e($flash['type']); ?>" style="margin-bottom:18px;"><?= e($flash['message']); ?></div>
    <?php endforeach; ?>

    <?php if ($error): ?>
        <div class="alert alert-danger" style="margin-bottom:18px;"><?= e($error); ?></div>
    <?php endif; ?>

    <form action="login.php" method="POST">
        <input type="hidden" name="csrf_token" value="<?= getCsrfToken(); ?>">

        <div class="form-group">
            <label class="form-label"><?= e(adminT('Staff Email Address', 'スタッフ用メールアドレス')); ?> *</label>
            <input type="email" name="email" class="form-control" required value="<?= e($_POST['email'] ?? 'admin@sweetchoice.jp'); ?>" placeholder="admin@sweetchoice.jp">
        </div>

        <div class="form-group">
            <label class="form-label"><?= e(adminT('Password', 'パスワード')); ?> *</label>
            <input type="password" name="password" class="form-control" required placeholder="••••••••">
        </div>

        <button type="submit" class="btn btn-primary btn-block btn-lg" style="margin-top:20px;">
            <?= e(adminT('Sign In to Dashboard', '管理画面へログイン')); ?> &rarr;
        </button>
    </form>

    <div style="margin-top:20px; background:#FAF6F7; border-radius:var(--radius-sm); padding:12px; font-size:0.82rem; color:var(--color-secondary-text); text-align:center;">
        <strong><?= e(adminT('Default Admin Credentials:', 'デフォルト管理者アカウント:')); ?></strong><br>
        <?= e(adminT('Email:', 'メール:')); ?> <code>admin@sweetchoice.jp</code> / <?= e(adminT('Password:', 'パスワード:')); ?> <code>admin123</code>
    </div>

    <div style="margin-top:16px; text-align:center;">
        <a href="../public/index.php" style="font-size:0.85rem; color:var(--color-secondary-text);">&larr; <?= e(adminT('Return to Customer Storefront', 'お客様向け店舗サイトへ戻る')); ?></a>
    </div>
</div>

</body>
</html>
