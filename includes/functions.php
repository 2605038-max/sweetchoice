<?php
/**
 * Sweet Choice - Core Helper Functions
 * Includes centralized currency formatting, cart, favorites, security, and rendering utilities.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Japanese Yen (JPY) Currency Formatter
 * Requirement: Japanese Yen (¥ / JPY) is the ONLY currency.
 * e.g. formatPrice(1280) => "¥1,280"
 */
function formatPrice($amount): string {
    $numericAmount = is_numeric($amount) ? (int)round((float)$amount) : 0;
    return '¥' . number_format($numericAmount);
}

/**
 * HTML Escaping / Sanitization Helper
 */
function e(?string $string): string {
    return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * Safe Input Sanitization
 */
function sanitizeInput(mixed $data): mixed {
    if (is_array($data)) {
        return array_map('sanitizeInput', $data);
    }
    return is_string($data) ? trim($data) : $data;
}

/**
 * Generate or retrieve CSRF token
 */
function getCsrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Verify submitted CSRF token
 */
function verifyCsrfToken(?string $token): bool {
    if (empty($token) || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Set flash message
 */
function setFlash(string $type, string $message): void {
    if (!isset($_SESSION['flash'])) {
        $_SESSION['flash'] = [];
    }
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

/**
 * Get and clear flash messages
 */
function getFlashes(): array {
    $flashes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $flashes;
}

/**
 * Session ID identifier for guest carts
 */
function getCartSessionId(): string {
    if (empty($_SESSION['cart_session_id'])) {
        $_SESSION['cart_session_id'] = session_id() ?: bin2hex(random_bytes(16));
    }
    return $_SESSION['cart_session_id'];
}

/**
 * Retrieve or create active Cart ID from MySQL
 */
function getOrCreateCartId(PDO $pdo): int {
    $userId = $_SESSION['user_id'] ?? null;
    $sessionId = getCartSessionId();

    if ($userId) {
        // Try finding by user_id first
        $stmt = $pdo->prepare("SELECT id FROM cart WHERE user_id = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([$userId]);
        $cart = $stmt->fetch();
        if ($cart) {
            return (int)$cart['id'];
        }

        // Check if there was an existing guest cart for this session, associate with user
        $stmt = $pdo->prepare("SELECT id FROM cart WHERE session_id = ? AND user_id IS NULL ORDER BY id DESC LIMIT 1");
        $stmt->execute([$sessionId]);
        $guestCart = $stmt->fetch();
        if ($guestCart) {
            $stmt = $pdo->prepare("UPDATE cart SET user_id = ? WHERE id = ?");
            $stmt->execute([$userId, $guestCart['id']]);
            return (int)$guestCart['id'];
        }

        // Create new cart for user
        $stmt = $pdo->prepare("INSERT INTO cart (user_id, session_id, created_at) VALUES (?, ?, NOW())");
        $stmt->execute([$userId, $sessionId]);
        return (int)$pdo->lastInsertId();
    } else {
        // Guest cart
        $stmt = $pdo->prepare("SELECT id FROM cart WHERE session_id = ? AND user_id IS NULL ORDER BY id DESC LIMIT 1");
        $stmt->execute([$sessionId]);
        $cart = $stmt->fetch();
        if ($cart) {
            return (int)$cart['id'];
        }

        $stmt = $pdo->prepare("INSERT INTO cart (user_id, session_id, created_at) VALUES (NULL, ?, NOW())");
        $stmt->execute([$sessionId]);
        return (int)$pdo->lastInsertId();
    }
}

/**
 * Get total quantity count of items in the current cart
 */
function getCartItemCount(PDO $pdo): int {
    $cartId = getOrCreateCartId($pdo);
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM cart_items WHERE cart_id = ?");
    $stmt->execute([$cartId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Get total favorites count for current user
 */
function getFavoritesCount(PDO $pdo): int {
    $userId = $_SESSION['user_id'] ?? null;
    if (!$userId) {
        $favs = $_SESSION['guest_favorites'] ?? [];
        return count($favs);
    }
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM favorites WHERE user_id = ?");
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Check if a product is favorited
 */
function isProductFavorited(PDO $pdo, int $productId, ?int $userId = null): bool {
    if (!$userId && isset($_SESSION['user_id'])) {
        $userId = (int)$_SESSION['user_id'];
    }
    if (!$userId) {
        $favs = $_SESSION['guest_favorites'] ?? [];
        return in_array($productId, $favs, true);
    }
    $stmt = $pdo->prepare("SELECT 1 FROM favorites WHERE user_id = ? AND product_id = ?");
    $stmt->execute([$userId, $productId]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Retrieve shop setting from database
 */
function getShopSetting(PDO $pdo, string $key, string $default = ''): string {
    static $settingsCache = [];
    if (isset($settingsCache[$key])) {
        return $settingsCache[$key];
    }
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM shop_settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        $val = $stmt->fetchColumn();
        $settingsCache[$key] = ($val !== false) ? $val : $default;
        return $settingsCache[$key];
    } catch (Exception $e) {
        return $default;
    }
}

/**
 * Return formatted badge HTML for product availability
 */
function renderAvailabilityBadge(string $availability): string {
    switch ($availability) {
        case 'sold_out':
            return '<span class="badge badge-sold-out">' . e(__('out_of_stock', 'Sold Out')) . '</span>';
        case 'limited':
            return '<span class="badge badge-limited">' . e(__('limited_stock', 'Limited')) . '</span>';
        case 'available':
        default:
            return '<span class="badge badge-available">' . e(__('available', 'Available')) . '</span>';
    }
}

/**
 * Return stars HTML (1 to 5)
 */
function renderStars(float $rating): string {
    $fullStars = floor($rating);
    $halfStar = ($rating - $fullStars) >= 0.5;
    $emptyStars = 5 - $fullStars - ($halfStar ? 1 : 0);

    $html = '<div class="star-rating" title="' . number_format($rating, 1) . ' / 5">';
    for ($i = 0; $i < $fullStars; $i++) {
        $html .= '<span class="star star-full">★</span>';
    }
    if ($halfStar) {
        $html .= '<span class="star star-half">★</span>';
    }
    for ($i = 0; $i < $emptyStars; $i++) {
        $html .= '<span class="star star-empty">☆</span>';
    }
    $html .= '</div>';
    return $html;
}

/**
 * Return order status badge HTML
 */
function renderOrderStatusBadge(string $status): string {
    $class = match($status) {
        'Completed', 'Delivered' => 'badge-status-completed',
        'Order Received' => 'badge-status-received',
        'Preparing' => 'badge-status-preparing',
        'Ready for Pickup', 'Out for Delivery' => 'badge-status-active',
        'Cancelled' => 'badge-status-cancelled',
        default => 'badge-status-default'
    };

    $statusKey = match($status) {
        'Order Received' => 'status_received',
        'Preparing' => 'status_preparing',
        'Ready for Pickup' => 'status_ready_pickup',
        'Out for Delivery' => 'status_out_delivery',
        'Completed' => 'status_completed',
        'Delivered' => 'status_delivered',
        'Cancelled' => 'status_cancelled',
        default => ''
    };

    $label = $statusKey ? __($statusKey, $status) : $status;
    return '<span class="badge ' . $class . '">' . e($label) . '</span>';
}

/**
 * Handle image file uploads safely across environments (Windows/MAMP, Linux, macOS)
 *
 * @param array $file $_FILES item
 * @param string $targetDir Target folder path
 * @param string $prefix File name prefix (e.g. 'prod_', 'cat_', 'banner_')
 * @param int $maxBytes Maximum file size (default 5MB)
 * @return array ['success' => bool, 'filename' => string|null, 'error' => string|null]
 */
function handleImageUpload(array $file, string $targetDir, string $prefix = 'img_', int $maxBytes = 5242880): array {
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['success' => false, 'filename' => null, 'error' => 'No file uploaded.'];
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        $msg = match ($file['error']) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The uploaded file exceeds the maximum allowed file size.',
            UPLOAD_ERR_PARTIAL => 'The uploaded file was only partially uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing a temporary folder on the server.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk.',
            UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the file upload.',
            default => 'Unknown file upload error (code: ' . $file['error'] . ').'
        };
        return ['success' => false, 'filename' => null, 'error' => $msg];
    }

    if ($file['size'] > $maxBytes) {
        $mb = round($maxBytes / (1024 * 1024), 1);
        return ['success' => false, 'filename' => null, 'error' => "Image exceeds {$mb}MB size limit."];
    }

    $ext = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    if (!in_array($ext, $allowedExts, true)) {
        return ['success' => false, 'filename' => null, 'error' => 'Invalid image format. Allowed formats: JPG, JPEG, PNG, WEBP, GIF.'];
    }

    // Verify image authenticity safely without hard dependency on fileinfo extension
    $isValid = false;
    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    if (function_exists('getimagesize')) {
        $imgInfo = @getimagesize($file['tmp_name']);
        if ($imgInfo !== false && in_array($imgInfo['mime'] ?? '', $allowedMimes, true)) {
            $isValid = true;
        }
    } elseif (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        if (in_array($mime, $allowedMimes, true)) {
            $isValid = true;
        }
    } elseif (function_exists('mime_content_type')) {
        $mime = @mime_content_type($file['tmp_name']);
        if (in_array($mime, $allowedMimes, true)) {
            $isValid = true;
        }
    } else {
        $isValid = true; // Fallback to extension check
    }

    if (!$isValid) {
        return ['success' => false, 'filename' => null, 'error' => 'The uploaded file does not appear to be a valid image.'];
    }

    // Ensure target folder exists
    if (!is_dir($targetDir)) {
        if (!@mkdir($targetDir, 0777, true) && !is_dir($targetDir)) {
            return ['success' => false, 'filename' => null, 'error' => 'Target upload directory could not be created.'];
        }
    }

    $randomPart = bin2hex(random_bytes(4));
    $newFilename = $prefix . time() . '_' . $randomPart . '.' . $ext;
    $targetPath = rtrim($targetDir, '/\\') . DIRECTORY_SEPARATOR . $newFilename;

    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        return ['success' => false, 'filename' => null, 'error' => 'Failed to save uploaded image. Please check directory permissions.'];
    }

    return ['success' => true, 'filename' => $newFilename, 'error' => null];
}

/**
 * Return allowed payment method codes for a given fulfillment type.
 * - Dine-in: credit_card, online_pay, cash
 * - Store Pickup: credit_card, online_pay
 * - Local Delivery: credit_card, online_pay
 */
function getAllowedPaymentMethodsForFulfillment(string $fulfillment): array {
    return match ($fulfillment) {
        'dine_in'  => ['credit_card', 'online_pay', 'cash'],
        'pickup'   => ['credit_card', 'online_pay'],
        'delivery' => ['credit_card', 'online_pay'],
        default    => [],
    };
}

/**
 * Return supported Online Payment providers and their demonstration info labels.
 */
function getOnlinePaymentProviders(): array {
    return [
        'PayPay'      => 'PayPay: Demo Payment Information',
        'au PAY'      => 'au PAY: Demo Payment Information',
        'Rakuten Pay' => 'Rakuten Pay: Demo Payment Information',
    ];
}

/**
 * Return localized display label for a fulfillment type.
 */
function formatFulfillmentLabel(string $fulfillment): string {
    return match ($fulfillment) {
        'dine_in'  => __('dine_in_option', 'Dine-in (店内)'),
        'pickup'   => __('pickup_option', 'Store Pickup'),
        'delivery' => __('delivery_option', 'Local Delivery'),
        default    => ucfirst(str_replace('_', ' ', $fulfillment)),
    };
}

/**
 * Return localized display label for a payment method and optional provider.
 */
function formatPaymentMethodLabel(string $method, ?string $provider = null): string {
    $base = match ($method) {
        'credit_card' => isJapanese() ? 'クレジットカード / デビットカード' : 'Credit / Debit Card',
        'online_pay'  => isJapanese() ? 'オンライン決済' : 'Online Payment',
        'cash', 'cash_on_fulfillment' => isJapanese() ? '現金' : 'Cash',
        default => ucfirst(str_replace('_', ' ', $method)),
    };
    if ($method === 'online_pay' && !empty($provider)) {
        return $base . ' (' . $provider . ')';
    }
    return $base;
}

/**
 * Idempotently ensure `orders.paid_at` and `orders.payment_confirmed_by` exist
 * on whichever MySQL instance is connected (safe, cached once per request).
 */
function ensureOrderPaymentColumns(PDO $pdo): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    try {
        $stmt = $pdo->prepare("
            SELECT COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'orders'
              AND COLUMN_NAME IN ('paid_at', 'payment_confirmed_by')
        ");
        $stmt->execute();
        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (!in_array('paid_at', $existing, true)) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN paid_at DATETIME NULL DEFAULT NULL COMMENT 'Actual date/time payment was confirmed' AFTER payment_status");
            $pdo->exec("UPDATE orders SET paid_at = created_at WHERE payment_status = 'paid' AND paid_at IS NULL");
        }
        if (!in_array('payment_confirmed_by', $existing, true)) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN payment_confirmed_by INT NULL DEFAULT NULL COMMENT 'Staff user ID who confirmed cash payment' AFTER paid_at");
        }
    } catch (Throwable $e) {
        error_log('ensureOrderPaymentColumns warning: ' . $e->getMessage());
    }
}

/**
 * Render clean payment status badge HTML ('PAYMENT PENDING' or 'PAID').
 */
function renderPaymentStatusBadge(string $paymentStatus): string {
    $isPaid = strtolower(trim($paymentStatus)) === 'paid';
    if ($isPaid) {
        $label = __('payment_badge_paid', 'PAID');
        return '<span class="badge badge-payment-paid">' . e($label) . '</span>';
    }
    $label = __('payment_badge_pending', 'PAYMENT PENDING');
    return '<span class="badge badge-payment-pending">' . e($label) . '</span>';
}

/**
 * Verify whether the current session is authorized to view or download a receipt for $order.
 * - Authorized admin/staff
 * - Logged-in customer who owns the order (`orders.user_id === $_SESSION['user_id']`)
 * - Current browser session that just placed the order
 * - Verified guest lookup session for legacy guest orders
 */
function canAccessOrderReceipt(array $order): bool {
    $orderNumber = (string)($order['order_number'] ?? '');
    if ($orderNumber === '') {
        return false;
    }
    if (function_exists('isLoggedIn') && isLoggedIn()) {
        if (function_exists('isAdmin') && isAdmin()) {
            return true;
        }
        if ((int)($order['user_id'] ?? 0) > 0 && (int)$order['user_id'] === (int)($_SESSION['user_id'] ?? 0)) {
            return true;
        }
    }
    if (in_array($orderNumber, $_SESSION['recent_order_numbers'] ?? [], true)) {
        return true;
    }
    if (in_array($orderNumber, $_SESSION['verified_lookup_orders'] ?? [], true)) {
        return true;
    }
    return false;
}

// Product Pairing & Inventory-Based Discount System
require_once __DIR__ . '/pairings.php';

