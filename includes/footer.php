<?php
/**
 * Sweet Choice - Common Page Footer
 */

$shopHoursSetting = trim((string)getShopSetting($pdo, 'business_hours_display', ''));
$shopPhone = getShopSetting($pdo, 'shop_phone', '+81 3-5555-0199');
$shopEmail = getShopSetting($pdo, 'shop_email', 'contact@sweetchoice.jp');
$shopAddressSetting = trim((string)getShopSetting($pdo, 'shop_address', ''));

$defaultAddresses = ['', 'Ginza 4-2-11, Chuo-ku, Tokyo 104-0061, Japan'];
$defaultHours = ['', 'Mon - Sun: 10:00 AM - 8:00 PM', 'Mon–Sun: 10:00 AM – 8:00 PM', '10:00 AM - 8:00 PM'];

$shopAddress = (isJapanese() || in_array($shopAddressSetting, $defaultAddresses, true))
    ? __('footer_store_address', isJapanese() ? '〒104-0061 東京都中央区銀座4丁目2-11' : 'Ginza 4-2-11, Chuo-ku, Tokyo 104-0061, Japan')
    : $shopAddressSetting;

$shopHours = (isJapanese() || in_array($shopHoursSetting, $defaultHours, true))
    ? __('footer_business_hours_value', isJapanese() ? '月曜日～日曜日：10:00～20:00' : 'Mon–Sun: 10:00 AM – 8:00 PM')
    : $shopHoursSetting;
?>
</main>

<footer class="site-footer">
    <div class="container">
        <div class="footer-grid">
            <!-- Brand Column -->
            <div class="footer-col brand-col">
                <div class="footer-brand">
                    <a href="index.php" class="brand-wrapper brand-wrapper-footer" aria-label="Sweet Choice">
                        <span class="brand-emblem" aria-hidden="true">
                            <svg class="brand-emblem-svg" viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <circle class="emblem-seal-bg" cx="24" cy="24" r="22.5" fill="#382118"/>
                                <circle class="emblem-ring-inner" cx="24" cy="24" r="18.6" stroke="#E7D4C3" stroke-width="0.95"/>
                                <circle cx="24" cy="5.4" r="1.05" fill="#D99AA2"/>
                                <circle cx="24" cy="42.6" r="1.05" fill="#D99AA2"/>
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
                            <span class="brand-subtext">ATELIER GINZA TOKYO</span>
                        </span>
                    </a>
                </div>
                <p class="footer-about-text">
                    <?= e(__('footer_about', 'Sweet Choice is an artisanal Japanese dessert shop bringing delicate, cloud-soft pastries and seasonal confections to sweet lovers.')); ?>
                </p>
                <div class="footer-lang-switch">
                    <a href="?lang=en" class="<?= getCurrentLang() === 'en' ? 'active' : ''; ?>">English</a>
                    <span class="divider">/</span>
                    <a href="?lang=ja" class="<?= getCurrentLang() === 'ja' ? 'active' : ''; ?>">日本語</a>
                </div>
            </div>

            <!-- Quick Links -->
            <div class="footer-col">
                <h4><?= e(__('footer_links', 'Collections & Links')); ?></h4>
                <ul>
                    <li><a href="index.php"><?= e(__('nav_home', 'Home')); ?></a></li>
                    <li><a href="category.php"><?= e(__('nav_category', 'All Desserts')); ?></a></li>
                    <li><a href="cart.php"><?= e(__('nav_cart', 'Shopping Cart')); ?></a></li>
                    <li><a href="favorites.php"><?= e(__('nav_favorites', 'Saved Favorites')); ?></a></li>
                    <li><a href="orders.php"><?= e(__('nav_orders', 'Order Tracking')); ?></a></li>
                    <li><a href="account.php"><?= e(__('nav_account', 'My Account')); ?></a></li>
                </ul>
            </div>

            <!-- Boutique Hours & Fulfillment -->
            <div class="footer-col">
                <h4><?= e(__('footer_hours', 'Boutique Hours')); ?></h4>
                <p class="footer-text">
                    <strong><?= e(__('footer_business_hours_label', isJapanese() ? '営業時間：' : 'Business Hours:')); ?></strong><br>
                    <?= e($shopHours); ?>
                </p>
                <p class="footer-text footer-subnote">
                    <?= e(__('footer_fulfillment_note', isJapanese() ? '銀座本店でのお受け取り・指定地域への配達に対応' : 'Pickup at Ginza Main Store / Designated Delivery Available')); ?>
                </p>
                <div class="footer-badge-jpy">
                    <?= isJapanese() ? '日本円（¥ / JPY）税込表示' : 'Exclusively Japanese Yen (¥ / JPY)'; ?>
                </div>
            </div>

            <!-- Contact & Location -->
            <div class="footer-col">
                <h4><?= e(__('footer_contact', 'Store Information')); ?></h4>
                <p class="footer-text"><?= e($shopAddress); ?></p>
                <p class="footer-text"><?= e(__('footer_tel_label', isJapanese() ? '電話番号：' : 'Tel: ')); ?><?= e($shopPhone); ?></p>
                <p class="footer-text"><?= e(__('footer_email_label', isJapanese() ? 'メール：' : 'Email: ')); ?><?= e($shopEmail); ?></p>
                <div class="footer-legal-links">
                    <a href="#privacy"><?= e(__('footer_privacy_policy', isJapanese() ? 'プライバシーポリシー' : 'Privacy Policy')); ?></a>
                    <span>•</span>
                    <a href="#terms"><?= e(__('footer_terms_of_service', isJapanese() ? '利用規約' : 'Terms of Service')); ?></a>
                </div>
            </div>
        </div>

        <div class="footer-bottom">
            <div class="footer-copyright">&copy; <?= date('Y'); ?> <?= e(__('copyright', 'Sweet Choice Confectionery Co., Ltd. All rights reserved.')); ?></div>
            <div class="footer-currency-notice"><?= e(__('all_prices_jpy', 'All prices are displayed in Japanese Yen (JPY / ¥) including consumption tax.')); ?></div>
        </div>
    </div>
</footer>

<!-- Application Scripts -->
<script src="../assets/js/main.js?v=<?= file_exists(__DIR__ . '/../assets/js/main.js') ? filemtime(__DIR__ . '/../assets/js/main.js') : time(); ?>"></script>
<script src="../assets/js/slider.js?v=<?= file_exists(__DIR__ . '/../assets/js/slider.js') ? filemtime(__DIR__ . '/../assets/js/slider.js') : time(); ?>"></script>
<script src="../assets/js/recommendation.js?v=<?= file_exists(__DIR__ . '/../assets/js/recommendation.js') ? filemtime(__DIR__ . '/../assets/js/recommendation.js') : time(); ?>"></script>

</body>
</html>
