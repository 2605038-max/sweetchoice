<?php
/**
 * Sweet Choice - Admin Panel Bilingual Localization Helper (English / 日本語)
 *
 * Strictly scoped to the Admin Panel (admin/*).
 * Uses its own session key ($_SESSION['admin_lang']), cookie ('sweetchoice_admin_lang'),
 * and query parameter (?admin_lang=en|ja) so it NEVER interferes with the customer storefront's
 * language settings ($_SESSION['lang'] / 'sweetchoice_lang').
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Initialize and persist Admin Panel language preference.
 */
function initAdminLanguage(): void {
    $supported = ['en', 'ja'];

    if (isset($_GET['admin_lang'])) {
        $requested = strtolower(trim((string)$_GET['admin_lang']));
        if (in_array($requested, $supported, true)) {
            $_SESSION['admin_lang'] = $requested;
            if (!headers_sent()) {
                setcookie('sweetchoice_admin_lang', $requested, [
                    'expires' => time() + (86400 * 365),
                    'path' => '/',
                    'samesite' => 'Lax',
                ]);
            }

            // Redirect cleanly on GET requests so ?admin_lang= doesn't linger in URLs
            if (
                PHP_SAPI !== 'cli'
                && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
                && !headers_sent()
            ) {
                $params = $_GET;
                unset($params['admin_lang']);
                $script = basename($_SERVER['PHP_SELF'] ?? 'index.php');
                $redirectUrl = $script . (!empty($params) ? ('?' . http_build_query($params)) : '');
                header('Location: ' . $redirectUrl);
                exit;
            }
        }
    }

    if (!isset($_SESSION['admin_lang']) || !in_array($_SESSION['admin_lang'], $supported, true)) {
        $cookieLang = strtolower(trim((string)($_COOKIE['sweetchoice_admin_lang'] ?? '')));
        if (in_array($cookieLang, $supported, true)) {
            $_SESSION['admin_lang'] = $cookieLang;
        } else {
            $_SESSION['admin_lang'] = 'en';
        }
    }
}

initAdminLanguage();

/**
 * Return active Admin Panel language code ('en' or 'ja').
 */
function getAdminLang(): string {
    return (($_SESSION['admin_lang'] ?? 'en') === 'ja') ? 'ja' : 'en';
}

/**
 * Check whether the Admin Panel is currently in Japanese mode.
 */
function isAdminJapanese(): bool {
    return getAdminLang() === 'ja';
}

/**
 * Return the localized string for the Admin Panel.
 */
function adminT(string $en, string $ja): string {
    return isAdminJapanese() ? $ja : $en;
}

/**
 * Build a language-switch URL for the current admin page while preserving all existing query params.
 */
function adminLangUrl(string $lang): string {
    $lang = ($lang === 'ja') ? 'ja' : 'en';
    $params = $_GET;
    $params['admin_lang'] = $lang;
    $script = basename($_SERVER['PHP_SELF'] ?? 'index.php');
    return $script . '?' . http_build_query($params);
}

/**
 * Return localized admin order status label (independent of storefront language).
 */
function adminOrderStatusLabel(string $status): string {
    if (!isAdminJapanese()) {
        return $status;
    }
    return match ($status) {
        'Order Received' => '受付済み',
        'Preparing' => '準備中',
        'Ready for Pickup' => 'お渡し準備完了',
        'Out for Delivery' => '配達中',
        'Completed' => '完了',
        'Delivered' => '配達完了',
        'Cancelled' => 'キャンセル',
        default => $status,
    };
}

/**
 * Render admin order status badge HTML using Admin Panel language.
 */
function renderAdminOrderStatusBadge(string $status): string {
    $class = match ($status) {
        'Completed', 'Delivered' => 'badge-status-completed',
        'Order Received' => 'badge-status-received',
        'Preparing' => 'badge-status-preparing',
        'Ready for Pickup', 'Out for Delivery' => 'badge-status-active',
        'Cancelled' => 'badge-status-cancelled',
        default => 'badge-status-default',
    };
    $label = adminOrderStatusLabel($status);
    return '<span class="badge ' . $class . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
}

/**
 * Render admin payment status badge HTML ('PAYMENT PENDING' / 'お支払い待ち' or 'PAID' / 'お支払い済み').
 */
function renderAdminPaymentStatusBadge(string $paymentStatus): string {
    $isPaid = strtolower(trim($paymentStatus)) === 'paid';
    if ($isPaid) {
        $label = adminT('PAID', 'お支払い済み');
        return '<span class="badge badge-payment-paid">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
    }
    $label = adminT('PAYMENT PENDING', 'お支払い待ち');
    return '<span class="badge badge-payment-pending">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
}

/**
 * Return localized fulfillment method label for the Admin Panel.
 */
function adminFulfillmentLabel(string $fulfillment): string {
    return match (strtolower(trim($fulfillment))) {
        'dine_in' => adminT('Dine-in (店内)', '店内飲食'),
        'delivery' => adminT('Local Delivery', '配達'),
        'pickup' => adminT('Store Pickup', '店舗受取'),
        default => $fulfillment,
    };
}

/**
 * Return localized payment method label for the Admin Panel.
 */
function adminPaymentMethodLabel(string $method, ?string $provider = null): string {
    $m = strtolower(trim($method));
    $p = trim((string)$provider);

    if ($m === 'cash') {
        return adminT('Cash (Counter)', '現金（店頭レジ）');
    }
    if ($m === 'card') {
        return adminT('Credit / Debit Card', 'クレジットカード・デビットカード');
    }
    if ($m === 'wallet') {
        $base = adminT('Digital Wallet', '電子マネー・QR決済');
        return $p !== '' ? ($base . ' (' . $p . ')') : $base;
    }
    if ($m === 'paypay') {
        return 'PayPay';
    }
    if ($m === 'apple_pay') {
        return 'Apple Pay';
    }
    if ($m === 'google_pay') {
        return 'Google Pay';
    }
    $label = ucfirst(str_replace('_', ' ', $m));
    return $p !== '' ? ($label . ' (' . $p . ')') : $label;
}

/**
 * Return localized product availability badge HTML for the Admin Panel.
 */
function renderAdminAvailabilityBadge(string $availability): string {
    return match ($availability) {
        'sold_out' => '<span class="badge badge-sold-out">' . htmlspecialchars(adminT('Sold Out', '売り切れ'), ENT_QUOTES, 'UTF-8') . '</span>',
        'limited' => '<span class="badge badge-limited">' . htmlspecialchars(adminT('Limited', '残りわずか'), ENT_QUOTES, 'UTF-8') . '</span>',
        default => '<span class="badge badge-available">' . htmlspecialchars(adminT('Available', '販売中'), ENT_QUOTES, 'UTF-8') . '</span>',
    };
}

/**
 * Return localized availability option label for dropdowns.
 */
function adminAvailabilityLabel(string $availability): string {
    return match ($availability) {
        'sold_out' => adminT('Sold Out', '売り切れ'),
        'limited' => adminT('Limited Stock', '残りわずか'),
        default => adminT('Available (In Stock)', '販売中（在庫あり）'),
    };
}

/**
 * Return localized user role label for the Admin Panel.
 */
function adminUserRoleLabel(string $role): string {
    return match (strtolower(trim($role))) {
        'admin' => adminT('Admin', '管理者'),
        'customer' => adminT('Customer', '顧客'),
        default => ucfirst($role),
    };
}

/**
 * Return localized product/category display name if Japanese column exists, falling back cleanly.
 */
function adminLocalizedName(array $row, string $enKey = 'name', string $jaKey = 'name_ja'): string {
    if (isAdminJapanese() && !empty($row[$jaKey])) {
        return (string)$row[$jaKey];
    }
    return (string)($row[$enKey] ?? '');
}
