<?php
/**
 * Sweet Choice - Admin Header & Navigation
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/lang.php';

$pdo = getDB();
requireAdmin('login.php');

$adminUser = getCurrentUser($pdo);
$adminScript = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="<?= getAdminLang(); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= isset($adminTitle) ? e($adminTitle) . ' | ' . e(adminT('Sweet Choice Staff', 'Sweet Choice 管理画面')) : e(adminT('Sweet Choice Staff Portal', 'Sweet Choice スタッフ管理ポータル')); ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Noto+Sans+JP:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        body {
            font-family: 'Plus Jakarta Sans', 'Noto Sans JP', -apple-system, BlinkMacSystemFont, sans-serif;
        }
        .admin-nav {
            position: sticky;
            top: 0;
            z-index: 1000;
            background: #2D2224;
            color: #FAF4F4;
            padding: 0 20px;
            border-bottom: 1px solid rgba(231, 182, 188, 0.14);
            transition: background-color 0.28s ease, border-color 0.28s ease, box-shadow 0.28s ease, backdrop-filter 0.28s ease;
        }
        .admin-nav.scrolled {
            background: rgba(45, 34, 36, 0.94);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            border-bottom-color: rgba(231, 182, 188, 0.28);
            box-shadow: 0 4px 18px rgba(24, 15, 17, 0.22);
        }
        .admin-nav-inner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            min-height: 66px;
            max-width: 1520px;
            margin: 0 auto;
        }
        .admin-brand {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-shrink: 0;
        }
        .admin-brand-link {
            color: #FFFFFF;
            font-weight: 700;
            font-size: 1rem;
            letter-spacing: -0.2px;
            white-space: nowrap;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
        }
        .admin-brand-link:hover {
            color: #FAF4F4;
        }
        .admin-badge {
            background: rgba(231, 182, 188, 0.22);
            color: #E7B6BC;
            font-size: 0.68rem;
            letter-spacing: 0.6px;
            padding: 3px 7px;
            border-radius: 5px;
            font-weight: 700;
            white-space: nowrap;
            flex-shrink: 0;
        }
        .admin-menu-links {
            display: flex;
            list-style: none;
            gap: 2px;
            align-items: center;
            justify-content: center;
            margin: 0;
            padding: 0;
            flex: 1 1 auto;
            min-width: max-content;
        }
        .admin-menu-links li {
            display: flex;
            align-items: center;
            flex-shrink: 0;
        }
        .admin-menu-links a {
            display: inline-flex;
            align-items: center;
            color: #DABFBE;
            font-size: 0.825rem;
            font-weight: 500;
            padding: 7px 8px;
            border-radius: 7px;
            white-space: nowrap;
            text-decoration: none;
            transition: background-color 0.16s ease, color 0.16s ease;
        }
        .admin-menu-links a:hover {
            color: #FFFFFF;
            background: rgba(231, 182, 188, 0.16);
        }
        .admin-menu-links a.active,
        .admin-dropdown-trigger.active {
            color: #FFFFFF;
            background: rgba(231, 182, 188, 0.24);
            font-weight: 600;
        }
        .admin-nav-dropdown {
            position: relative;
        }
        .admin-dropdown-trigger {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            background: none;
            border: none;
            color: #DABFBE;
            font-family: inherit;
            font-size: 0.825rem;
            font-weight: 500;
            padding: 7px 8px;
            border-radius: 7px;
            white-space: nowrap;
            cursor: pointer;
            transition: background-color 0.16s ease, color 0.16s ease;
        }
        .admin-dropdown-trigger:hover,
        .admin-nav-dropdown.open .admin-dropdown-trigger {
            color: #FFFFFF;
            background: rgba(231, 182, 188, 0.16);
        }
        .admin-dropdown-caret {
            font-size: 0.68rem;
            opacity: 0.85;
            transition: transform 0.16s ease;
        }
        .admin-nav-dropdown.open .admin-dropdown-caret {
            transform: rotate(180deg);
        }
        .admin-dropdown-menu {
            display: none;
            position: absolute;
            top: calc(100% + 6px);
            left: 0;
            min-width: 210px;
            background: #2D2224;
            border: 1px solid rgba(231, 182, 188, 0.28);
            border-radius: 10px;
            padding: 6px;
            box-shadow: 0 12px 28px rgba(0, 0, 0, 0.28);
            z-index: 1010;
            list-style: none;
            margin: 0;
        }
        .admin-nav-dropdown.open .admin-dropdown-menu {
            display: block;
        }
        .admin-dropdown-menu li {
            display: block;
        }
        .admin-dropdown-menu a {
            display: flex;
            align-items: center;
            width: 100%;
            padding: 9px 12px;
            border-radius: 6px;
            font-size: 0.85rem;
            color: #EAD6D6;
            box-sizing: border-box;
        }
        .admin-dropdown-menu a:hover {
            background: rgba(231, 182, 188, 0.2);
            color: #FFFFFF;
        }
        .admin-dropdown-menu a.sub-active {
            background: rgba(231, 182, 188, 0.26);
            color: #FFFFFF;
            font-weight: 600;
        }
        .admin-nav-actions {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 0.81rem;
            flex-shrink: 0;
            white-space: nowrap;
        }
        .admin-storefront-link {
            color: #E7B6BC;
            font-weight: 500;
            padding: 6px 6px;
            border-radius: 6px;
            text-decoration: none;
            transition: background-color 0.16s ease, color 0.16s ease;
        }
        .admin-storefront-link:hover {
            color: #FFFFFF;
            background: rgba(231, 182, 188, 0.14);
        }
        .admin-nav-divider {
            color: #776063;
            user-select: none;
        }
        .admin-lang-switch {
            display: inline-flex;
            align-items: center;
            background: rgba(231, 182, 188, 0.12);
            border: 1px solid rgba(231, 182, 188, 0.28);
            border-radius: 7px;
            padding: 2px;
            gap: 2px;
        }
        .admin-lang-option {
            padding: 4px 7px;
            border-radius: 5px;
            font-size: 0.76rem;
            font-weight: 600;
            color: #EAD6D6;
            text-decoration: none;
            line-height: 1.2;
            transition: background-color 0.16s ease, color 0.16s ease;
        }
        .admin-lang-option:hover {
            color: #FFFFFF;
            background: rgba(231, 182, 188, 0.18);
        }
        .admin-lang-option.active {
            background: #E7B6BC;
            color: #2D2224;
        }
        .admin-menu-toggle {
            display: none;
            align-items: center;
            justify-content: center;
            background: rgba(231, 182, 188, 0.14);
            color: #FAF4F4;
            border: 1px solid rgba(231, 182, 188, 0.28);
            border-radius: 7px;
            padding: 6px 10px;
            font-size: 0.84rem;
            font-weight: 600;
            cursor: pointer;
            white-space: nowrap;
        }
        .admin-menu-toggle:hover {
            background: rgba(231, 182, 188, 0.24);
        }
        .admin-content {
            max-width: 1300px;
            margin: 0 auto;
            padding: 30px 20px;
        }
        .admin-card {
            background: #FFFFFF;
            border: 1px solid var(--color-border);
            border-radius: var(--radius-md);
            padding: 24px;
            box-shadow: var(--shadow-sm);
            margin-bottom: 24px;
        }
        .admin-table {
            width: 100%;
            border-collapse: collapse;
        }
        .admin-table th {
            background: #FAF7F6;
            padding: 12px 14px;
            text-align: left;
            font-size: 0.85rem;
            color: var(--color-secondary-text);
            border-bottom: 1.5px solid var(--color-border);
        }
        .admin-table td {
            padding: 14px;
            border-bottom: 1px solid var(--color-border-light);
            font-size: 0.9rem;
            vertical-align: middle;
        }
        .admin-table tr:hover td {
            background: #FFFDFD;
        }
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 20px;
            margin-bottom: 30px;
        }
        .stat-card {
            background: #FFFFFF;
            border-radius: var(--radius-md);
            border: 1px solid var(--color-border);
            padding: 22px;
            box-shadow: var(--shadow-sm);
        }
        .stat-val {
            font-size: 2rem;
            font-weight: 700;
            color: var(--color-deep-plum);
            margin: 6px 0;
        }
        .stat-label {
            font-size: 0.82rem;
            color: var(--color-secondary-text);
            text-transform: uppercase;
            letter-spacing: 1px;
            font-weight: 600;
        }
        @media (max-width: 1420px) {
            .admin-nav {
                padding: 0 14px;
            }
            .admin-nav-inner {
                gap: 10px;
            }
            .admin-brand-link {
                font-size: 0.94rem;
            }
            .admin-menu-links {
                gap: 1px;
            }
            .admin-menu-links a,
            .admin-dropdown-trigger {
                font-size: 0.78rem;
                padding: 6px 6px;
            }
            .admin-nav-actions {
                gap: 6px;
                font-size: 0.77rem;
            }
            .admin-lang-option {
                padding: 3px 6px;
                font-size: 0.72rem;
            }
        }
        @media (max-width: 1260px) {
            .admin-nav-inner {
                flex-wrap: wrap;
                padding: 12px 0;
                min-height: auto;
                gap: 10px 16px;
            }
            .admin-menu-toggle {
                display: inline-flex;
            }
            .admin-menu-links {
                display: none;
                order: 3;
                flex: 1 0 100%;
                min-width: 0;
                flex-wrap: wrap;
                justify-content: flex-start;
                gap: 6px;
                padding-top: 10px;
                border-top: 1px solid rgba(231, 182, 188, 0.16);
            }
            .admin-menu-links.open {
                display: flex;
            }
            .admin-dropdown-menu {
                position: static;
                margin-top: 4px;
                box-shadow: none;
                background: rgba(255, 255, 255, 0.05);
            }
        }
        @media (max-width: 900px) {
            .stats-grid { grid-template-columns: 1fr 1fr; }
        }
        @media (max-width: 600px) {
            .admin-brand-link {
                font-size: 0.98rem;
            }
            .admin-nav-actions {
                width: 100%;
                justify-content: flex-end;
                padding-top: 6px;
                border-top: 1px solid rgba(231, 182, 188, 0.12);
            }
            .admin-menu-links a {
                padding: 7px 10px;
                font-size: 0.84rem;
            }
        }
    </style>
</head>
<body style="background:#FBF8F6;">

<header class="admin-nav">
    <div class="admin-nav-inner">
        <div class="admin-brand">
            <a href="index.php" class="admin-brand-link"><?= e(adminT('Sweet Choice Staff', 'Sweet Choice 管理')); ?></a>
            <span class="admin-badge"><?= e(adminT('ADMIN', '管理者')); ?></span>
        </div>

        <button type="button" class="admin-menu-toggle" id="admin-menu-toggle" aria-expanded="false" aria-controls="admin-menu-links">
            &#9776; <?= e(adminT('Menu', 'メニュー')); ?>
        </button>

        <?php
        $isProductsOrCats = ($adminScript === 'products.php' || $adminScript === 'categories.php');
        $isNewProductPage = ($adminScript === 'products.php' && (($_GET['action'] ?? '') === 'new'));
        ?>
        <ul class="admin-menu-links" id="admin-menu-links">
            <li><a href="index.php" class="<?= $adminScript === 'index.php' ? 'active' : ''; ?>"><?= e(adminT('Dashboard', 'ダッシュボード')); ?></a></li>
            <li class="admin-nav-dropdown" id="admin-products-dropdown">
                <button type="button"
                        class="admin-dropdown-trigger <?= $isProductsOrCats ? 'active' : ''; ?>"
                        id="admin-products-dropdown-btn"
                        aria-haspopup="true"
                        aria-expanded="false">
                    <span><?= e(adminT('Products & Categories', '商品・カテゴリー')); ?></span>
                    <span class="admin-dropdown-caret">&#9662;</span>
                </button>
                <ul class="admin-dropdown-menu" role="menu">
                    <li>
                        <a href="products.php" class="<?= ($adminScript === 'products.php' && !$isNewProductPage) ? 'sub-active' : ''; ?>">
                            <?= e(adminT('All Products', '商品一覧')); ?>
                        </a>
                    </li>
                    <li>
                        <a href="categories.php" class="<?= $adminScript === 'categories.php' ? 'sub-active' : ''; ?>">
                            <?= e(adminT('Manage Categories', 'カテゴリー管理')); ?>
                        </a>
                    </li>
                    <li>
                        <a href="products.php?action=new" class="<?= $isNewProductPage ? 'sub-active' : ''; ?>">
                            <?= e(adminT('+ Add New Product', '+ 新商品を追加')); ?>
                        </a>
                    </li>
                </ul>
            </li>
            <li><a href="tags.php" class="<?= $adminScript === 'tags.php' ? 'active' : ''; ?>"><?= e(adminT('Tags', 'タグ')); ?></a></li>
            <li><a href="pairings.php" class="<?= $adminScript === 'pairings.php' ? 'active' : ''; ?>"><?= e(adminT('Pairings & Discounts', 'ペアリング・割引')); ?></a></li>
            <li><a href="banners.php" class="<?= $adminScript === 'banners.php' ? 'active' : ''; ?>"><?= e(adminT('Banners', 'バナー')); ?></a></li>
            <li><a href="orders.php" class="<?= $adminScript === 'orders.php' ? 'active' : ''; ?>"><?= e(adminT('Orders', '注文管理')); ?></a></li>
            <li><a href="users.php" class="<?= $adminScript === 'users.php' ? 'active' : ''; ?>"><?= e(adminT('Users', 'ユーザー')); ?></a></li>
            <li><a href="reviews.php" class="<?= $adminScript === 'reviews.php' ? 'active' : ''; ?>"><?= e(adminT('Reviews', 'レビュー')); ?></a></li>
            <li><a href="settings.php" class="<?= $adminScript === 'settings.php' ? 'active' : ''; ?>"><?= e(adminT('Settings', '設定')); ?></a></li>
        </ul>

        <div class="admin-nav-actions">
            <div class="admin-lang-switch" role="group" aria-label="<?= e(adminT('Admin Language', '管理画面の言語')); ?>">
                <a href="<?= e(adminLangUrl('en')); ?>" class="admin-lang-option <?= !isAdminJapanese() ? 'active' : ''; ?>">English</a>
                <a href="<?= e(adminLangUrl('ja')); ?>" class="admin-lang-option <?= isAdminJapanese() ? 'active' : ''; ?>">日本語</a>
            </div>
            <span class="admin-nav-divider" aria-hidden="true">|</span>
            <a href="../public/index.php" target="_blank" class="admin-storefront-link"><?= e(adminT('View Storefront', '店舗サイトを見る')); ?> &rarr;</a>
        </div>
    </div>
</header>
<script>
(function() {
    var toggle = document.getElementById('admin-menu-toggle');
    var menu = document.getElementById('admin-menu-links');
    if (toggle && menu) {
        toggle.addEventListener('click', function() {
            var isOpen = menu.classList.toggle('open');
            toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        });
    }

    var dropdown = document.getElementById('admin-products-dropdown');
    var dropdownBtn = document.getElementById('admin-products-dropdown-btn');
    if (dropdown && dropdownBtn) {
        dropdownBtn.addEventListener('click', function(e) {
            e.stopPropagation();
            var isOpen = dropdown.classList.toggle('open');
            dropdownBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        });
        document.addEventListener('click', function(e) {
            if (!dropdown.contains(e.target)) {
                dropdown.classList.remove('open');
                dropdownBtn.setAttribute('aria-expanded', 'false');
            }
        });
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                dropdown.classList.remove('open');
                dropdownBtn.setAttribute('aria-expanded', 'false');
            }
        });
    }
    var adminNav = document.querySelector('.admin-nav');
    if (adminNav) {
        var handleAdminScroll = function() {
            if (window.scrollY > 10) {
                adminNav.classList.add('scrolled');
            } else {
                adminNav.classList.remove('scrolled');
            }
        };
        window.addEventListener('scroll', handleAdminScroll, { passive: true });
        window.addEventListener('pageshow', handleAdminScroll, { passive: true });
        handleAdminScroll();
    }
})();
</script>

<div class="container flash-container" style="max-width:1300px; padding:20px 20px 0 20px;">
    <?php foreach (getFlashes() as $flash): ?>
        <div class="alert alert-<?= e($flash['type']); ?>">
            <span><?= e($flash['message']); ?></span>
            <button type="button" style="background:none;border:none;cursor:pointer;font-weight:bold;" onclick="this.parentElement.remove();">&times;</button>
        </div>
    <?php endforeach; ?>
</div>

<main class="admin-content">
