<?php
/**
 * Sweet Choice - Main Navigation Bar Component
 */

$currentScript = basename($_SERVER['PHP_SELF']);
$cartCount = getCartItemCount($pdo);
$favCount = getFavoritesCount($pdo);
$currentLang = getCurrentLang();
?>



<!-- Main Sticky Navbar -->
<header class="site-navbar">
    <div class="container nav-container">
        <!-- Brand Logo -->
        <a href="index.php" class="brand-wrapper" aria-label="Sweet Choice - Home">
            <span class="brand-emblem" aria-hidden="true">
                <svg class="brand-emblem-svg" viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <!-- Solid Deep Espresso Heritage Patisserie Seal -->
                    <circle class="emblem-seal-bg" cx="24" cy="24" r="22.5" fill="#382118"/>
                    <!-- Precision Champagne-Cream Inner Hairline Ring -->
                    <circle class="emblem-ring-inner" cx="24" cy="24" r="18.6" stroke="#E7D4C3" stroke-width="0.95"/>
                    <!-- Minimal Cardinal Accent Dots -->
                    <circle cx="24" cy="5.4" r="1.05" fill="#D99AA2"/>
                    <circle cx="24" cy="42.6" r="1.05" fill="#D99AA2"/>
                    <!-- Bespoke Engraved Monogram SC -->
                    <text x="17.8" y="30.2" text-anchor="middle" font-family="'Cinzel', 'Playfair Display', Georgia, serif" font-size="16.5" font-weight="600" fill="#FAF6F0">S</text>
                    <circle cx="24" cy="24.2" r="1.15" fill="#D99AA2"/>
                    <text x="30.6" y="30.2" text-anchor="middle" font-family="'Cinzel', 'Playfair Display', Georgia, serif" font-size="16.5" font-weight="600" fill="#FAF6F0">C</text>
                </svg>
            </span>
            <span class="brand-divider" aria-hidden="true"></span>
            <span class="brand-identity">
                <span class="brand-text">
                    <span class="brand-word"><span class="brand-initial">S</span>weet</span>
                    <span class="brand-word"><span class="brand-initial">C</span>hoice</span>
                </span>
            </span>
        </a>

        <!-- Desktop Navigation Links -->
        <ul class="nav-links">
            <li class="nav-item <?= $currentScript === 'index.php' ? 'active' : ''; ?>">
                <a href="index.php"><?= e(__('nav_home', 'Home')); ?></a>
            </li>
            <li class="nav-item <?= $currentScript === 'category.php' ? 'active' : ''; ?>">
                <a href="category.php"><?= e(__('nav_category', 'Category')); ?></a>
            </li>
            <li class="nav-item <?= $currentScript === 'favorites.php' ? 'active' : ''; ?>">
                <a href="favorites.php">
                    <?= e(__('nav_favorites', 'Favorites')); ?>
                    <?php if ($favCount > 0): ?>
                        <span class="fav-counter"><?= $favCount; ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-item <?= $currentScript === 'orders.php' ? 'active' : ''; ?>">
                <a href="orders.php"><?= e(__('nav_orders', 'Orders')); ?></a>
            </li>
            <!-- Mini Game Navigation Item(new) -->
            <li class="nav-item">
                <a href="game/index.html?lang=<?= e($currentLang); ?>" class="nav-game-link" title="<?= isJapanese() ? '走るケーキゲームで遊ぶ' : 'Play Running Cake Game'; ?>">
                    <?= isJapanese() ? 'ミニゲーム' : 'Mini Game'; ?>
                </a>
            </li>
            <?php if (isLoggedIn()): ?>
                <li class="nav-item <?= $currentScript === 'account.php' ? 'active' : ''; ?>">
                    <a href="account.php"><?= e(__('nav_account', 'My Account')); ?></a>
                </li>
                <?php if (isAdmin()): ?>
                    <li class="nav-item">
                        <a href="../admin/index.php" class="nav-admin-link"><?= e(__('nav_admin', 'Admin Panel')); ?></a>
                    </li>
                <?php endif; ?>
                <li class="nav-item">
                    <a href="logout.php"><?= e(__('nav_logout', 'Logout')); ?></a>
                </li>
            <?php else: ?>
                <li class="nav-item <?= $currentScript === 'login.php' ? 'active' : ''; ?>">
                    <a href="login.php"><?= e(__('nav_login', 'Login')); ?></a>
                </li>
            <?php endif; ?>
        </ul>

        <!-- Action Icons & Language Switcher -->
        <div class="nav-actions">
            <!-- Language Switcher: EN | 日本語 -->
            <div class="lang-switch">
                <a href="?lang=en" class="<?= $currentLang === 'en' ? 'active' : ''; ?>">EN</a>
                <span class="lang-divider">/</span>
                <a href="?lang=ja" class="<?= $currentLang === 'ja' ? 'active' : ''; ?>">JA</a>
            </div>

            <!-- Cart Icon with dynamic counter -->
            <a href="cart.php" class="nav-btn-icon" title="<?= e(__('nav_cart', 'Cart')); ?>" aria-label="<?= e(__('nav_cart', 'Cart')); ?>">
                <svg class="cart-icon-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"></path>
                    <line x1="3" y1="6" x2="21" y2="6"></line>
                    <path d="M16 10a4 4 0 0 1-8 0"></path>
                </svg>
                <?php if ($cartCount > 0): ?>
                    <span class="badge-counter"><?= $cartCount; ?></span>
                <?php endif; ?>
            </a>

            <!-- Mobile Hamburger Button -->
            <button type="button" class="mobile-menu-btn" aria-label="Toggle navigation menu">
                <span></span>
                <span></span>
                <span></span>
            </button>
        </div>
    </div>
</header>
