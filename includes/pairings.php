<?php
/**
 * Sweet Choice - Unified Product Pricing (Special Offers) & Cake-Drink Pairing Bundle Engine
 *
 * Keeps two discount types strictly separate with a single database source of truth:
 *   A. Individual Product Sale (Special Offer):
 *      Stored on `products` (`sale_price`, `is_special_offer`, `sale_starts_at`, `sale_ends_at`).
 *      Displayed and charged identically across Special Offers, Categories, Product Detail,
 *      Search, Favorites, Recommendations, Cart, and Checkout.
 *      Automatically reverts to `products.price` when deactivated or expired.
 *
 *   B. Pairing Bundle Discount:
 *      Stored in `product_pairings` between cakes/desserts and drinks.
 *      Applies ONLY when BOTH paired products are present in the active cart.
 *      Removing either product automatically removes the bundle discount.
 *      Anti-double-discount rule: never stacks a second discount onto an item already on an
 *      active Individual Product Sale, and each cart unit can join at most one bundle.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

/**
 * SQL predicate for an active Individual Product Sale (Special Offer)
 */
function getActiveSpecialOfferSql(string $alias = 'p'): string {
    return "({$alias}.is_special_offer = 1"
         . " AND {$alias}.sale_price IS NOT NULL"
         . " AND {$alias}.sale_price > 0"
         . " AND {$alias}.sale_price < {$alias}.price"
         . " AND ({$alias}.sale_starts_at IS NULL OR {$alias}.sale_starts_at <= NOW())"
         . " AND ({$alias}.sale_ends_at IS NULL OR {$alias}.sale_ends_at >= NOW()))";
}

/**
 * SQL expression for effective selling price (for catalog sorting)
 */
function getEffectivePriceSql(string $alias = 'p'): string {
    return "CASE WHEN " . getActiveSpecialOfferSql($alias) . " THEN {$alias}.sale_price ELSE {$alias}.price END";
}

/**
 * Single shared product pricing source used across every storefront page, cart, and checkout.
 *
 * @param array $product Row from `products` table
 * @return array{
 *   original_price: int,
 *   current_price: int,
 *   is_on_sale: bool,
 *   sale_discount_amount: int,
 *   sale_discount_percent: int
 * }
 */
function getProductPricing(array $product): array {
    $originalPrice = max(0, (int)($product['price'] ?? 0));
    $salePriceRaw = $product['sale_price'] ?? null;
    $salePrice = ($salePriceRaw !== null && $salePriceRaw !== '') ? (int)$salePriceRaw : null;
    $isFlagged = !empty($product['is_special_offer']);

    $nowTs = time();
    $startsAt = !empty($product['sale_starts_at']) ? strtotime((string)$product['sale_starts_at']) : false;
    $endsAt = !empty($product['sale_ends_at']) ? strtotime((string)$product['sale_ends_at']) : false;

    $withinWindow = ($startsAt === false || $startsAt <= $nowTs)
                 && ($endsAt === false || $endsAt >= $nowTs);

    $isOnSale = ($isFlagged && $salePrice !== null && $salePrice > 0 && $salePrice < $originalPrice && $withinWindow);
    $currentPrice = $isOnSale ? $salePrice : $originalPrice;
    $discountAmount = $isOnSale ? ($originalPrice - $salePrice) : 0;
    $discountPercent = ($isOnSale && $originalPrice > 0)
        ? (int)round(($discountAmount / $originalPrice) * 100)
        : 0;

    return [
        'original_price' => $originalPrice,
        'current_price' => $currentPrice,
        'is_on_sale' => $isOnSale,
        'sale_discount_amount' => $discountAmount,
        'sale_discount_percent' => $discountPercent,
    ];
}

/**
 * Fetch active Special Offer products from the single shared `products` pricing source.
 */
function getActiveSpecialOffers(PDO $pdo, int $limit = 8): array {
    $offerWhere = getActiveSpecialOfferSql('p');
    $sql = "
        SELECT p.*, c.name_en AS category_name_en, c.name_ja AS category_name_ja, c.slug AS category_slug
        FROM products p
        JOIN categories c ON p.category_id = c.id
        WHERE {$offerWhere}
          AND p.availability != 'sold_out'
          AND p.stock > 0
        ORDER BY (p.price - p.sale_price) DESC, p.is_popular DESC, p.id ASC
        LIMIT ?
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$row) {
        $row['pricing'] = getProductPricing($row);
    }
    unset($row);

    return $rows;
}

/**
 * Retrieve global pairing bundle configuration settings
 */
function getPairingSettings(PDO $pdo): array {
    $enabled = getShopSetting($pdo, 'pairing_discount_enabled', '1');
    $threshold = (int)getShopSetting($pdo, 'pairing_inventory_threshold', '15');
    $defaultPercent = (int)getShopSetting($pdo, 'pairing_discount_percent', '10');

    return [
        'enabled' => ($enabled === '1' || $enabled === 'true' || $enabled === 1),
        'threshold' => max(0, $threshold),
        'default_percent' => max(1, min(100, $defaultPercent)),
    ];
}

/**
 * Check if a product belongs to the Drinks category
 */
function isDrinkProduct(PDO $pdo, int $productId): bool {
    static $cache = [];
    if (isset($cache[$productId])) {
        return $cache[$productId];
    }
    $stmt = $pdo->prepare("SELECT c.slug FROM products p JOIN categories c ON p.category_id = c.id WHERE p.id = ?");
    $stmt->execute([$productId]);
    $slug = $stmt->fetchColumn();
    $isDrink = ($slug === 'drinks');
    $cache[$productId] = $isDrink;
    return $isDrink;
}

/**
 * Compute pairing bundle discount between two paired products (e.g., Cake + Drink).
 *
 * Promotion rules:
 * - Bundle discount applies ONLY when both products are bought together.
 * - Uses each product's active selling price (`getProductPricing`).
 * - Anti-double-discount rule: percentage bundle discount applies only to a non-sale partner
 *   (preferring the Drink if not on an individual sale, else the Dessert/Cake if not on sale).
 *   If BOTH items already have active Individual Product Sales, bundle discount is ¥0 to prevent
 *   unintended double discounting.
 */
function computePairBundleDiscount(
    array $productA,
    array $productB,
    array $settings,
    ?int $customPercent = null,
    ?int $fixedBundleAmount = null
): array {
    $pricingA = getProductPricing($productA);
    $pricingB = getProductPricing($productB);

    $combinedCurrent = $pricingA['current_price'] + $pricingB['current_price'];
    $combinedOriginal = $pricingA['original_price'] + $pricingB['original_price'];

    if (!$settings['enabled']) {
        return [
            'is_eligible' => false,
            'discount_percent' => 0,
            'discount_amount' => 0,
            'target_product_id' => null,
            'skipped_double_discount' => false,
            'combined_original' => $combinedOriginal,
            'combined_current' => $combinedCurrent,
            'bundle_total' => $combinedCurrent,
        ];
    }

    // Identify drink vs dessert so rule is completely symmetric regardless of argument order
    $aIsDrink = (($productA['category_slug'] ?? '') === 'drinks');
    $bIsDrink = (($productB['category_slug'] ?? '') === 'drinks');

    if ($aIsDrink && !$bIsDrink) {
        $drink = $productA;
        $drinkPricing = $pricingA;
        $dessert = $productB;
        $dessertPricing = $pricingB;
    } else {
        $dessert = $productA;
        $dessertPricing = $pricingA;
        $drink = $productB;
        $drinkPricing = $pricingB;
    }

    // Determine which item (if any) can receive the bundle discount without double-discounting a sale item
    $targetProduct = null;
    $targetPricing = null;
    if (!$drinkPricing['is_on_sale']) {
        $targetProduct = $drink;
        $targetPricing = $drinkPricing;
    } elseif (!$dessertPricing['is_on_sale']) {
        $targetProduct = $dessert;
        $targetPricing = $dessertPricing;
    } else {
        // Both items already have active Individual Product Sales -> prevent double discounting
        return [
            'is_eligible' => false,
            'discount_percent' => 0,
            'discount_amount' => 0,
            'target_product_id' => null,
            'skipped_double_discount' => true,
            'combined_original' => $combinedOriginal,
            'combined_current' => $combinedCurrent,
            'bundle_total' => $combinedCurrent,
        ];
    }

    $discountAmount = 0;
    $discountPercent = 0;

    if ($fixedBundleAmount !== null && $fixedBundleAmount > 0) {
        $discountAmount = min($fixedBundleAmount, $targetPricing['current_price']);
        $discountPercent = $targetPricing['current_price'] > 0
            ? (int)round(($discountAmount / $targetPricing['current_price']) * 100)
            : 0;
    } else {
        $pct = ($customPercent !== null && $customPercent >= 0) ? $customPercent : $settings['default_percent'];
        if ($pct > 0) {
            $discountPercent = $pct;
            $discountAmount = (int)round($targetPricing['current_price'] * ($pct / 100));
            $discountAmount = min($discountAmount, $targetPricing['current_price']);
        }
    }

    $isEligible = ($discountAmount > 0);

    return [
        'is_eligible' => $isEligible,
        'discount_percent' => $isEligible ? $discountPercent : 0,
        'discount_amount' => $discountAmount,
        'target_product_id' => $isEligible ? (int)($targetProduct['product_id'] ?? $targetProduct['id']) : null,
        'skipped_double_discount' => false,
        'combined_original' => $combinedOriginal,
        'combined_current' => $combinedCurrent,
        'bundle_total' => max(0, $combinedCurrent - $discountAmount),
    ];
}

/**
 * Legacy-compatible wrapper (retained so any external caller never breaks).
 */
function calculateInventoryDiscount(int $originalPrice, int $stock, array $settings, ?int $customDiscount = null): array {
    $percent = ($settings['enabled'])
        ? (($customDiscount !== null && $customDiscount >= 0) ? $customDiscount : $settings['default_percent'])
        : 0;
    $discountAmount = (int)round($originalPrice * ($percent / 100));
    return [
        'is_eligible' => ($percent > 0 && $discountAmount > 0),
        'discount_percent' => $percent,
        'discount_amount' => $discountAmount,
        'original_price' => $originalPrice,
        'final_price' => max(0, $originalPrice - $discountAmount),
    ];
}

/**
 * Fetch curated bidirectional recommendations for a product detail page.
 * - On a Cake/Dessert page -> returns its curated recommended Drinks.
 * - On a Drink page -> returns its curated compatible Cakes/Desserts.
 * Uses explicit `product_pairings` relationships (checking forward then reverse)
 * and only falls back to opposite-category tag-compatible products if fewer than 3 exist.
 */
function getProductPairings(PDO $pdo, int $productId, int $limit = 4): array {
    $settings = getPairingSettings($pdo);

    $mainStmt = $pdo->prepare("
        SELECT p.*, c.slug AS category_slug, c.name_en AS category_name_en, c.name_ja AS category_name_ja
        FROM products p
        JOIN categories c ON p.category_id = c.id
        WHERE p.id = ?
    ");
    $mainStmt->execute([$productId]);
    $mainProduct = $mainStmt->fetch(PDO::FETCH_ASSOC);
    if (!$mainProduct) {
        return [];
    }
    $isDrink = ($mainProduct['category_slug'] === 'drinks');

    // 1. Fetch curated forward pairings (product_id -> paired_product_id)
    $stmt = $pdo->prepare("
        SELECT pp.id AS pairing_id, pp.custom_discount_percent, pp.bundle_discount_amount,
               pp.pairing_note_en, pp.pairing_note_ja, pp.sort_order,
               p.*,
               c.slug AS category_slug, c.name_en AS category_name_en, c.name_ja AS category_name_ja
        FROM product_pairings pp
        JOIN products p ON pp.paired_product_id = p.id
        JOIN categories c ON p.category_id = c.id
        WHERE pp.product_id = ?
          AND pp.is_active = 1
          AND p.availability != 'sold_out'
          AND p.stock > 0
        ORDER BY pp.sort_order ASC, p.is_popular DESC, p.id ASC
        LIMIT ?
    ");
    $stmt->bindValue(1, $productId, PDO::PARAM_INT);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();
    $pairings = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $existingIds = array_map('intval', array_column($pairings, 'id'));
    $existingIds[] = $productId;

    // 2. Also pull curated reverse pairings (paired_product_id -> product_id) if fewer than $limit
    if (count($pairings) < $limit) {
        $neededRev = $limit - count($pairings);
        $placeholders = implode(',', array_fill(0, count($existingIds), '?'));
        $revSql = "
            SELECT pp.id AS pairing_id, pp.custom_discount_percent, pp.bundle_discount_amount,
                   pp.pairing_note_en, pp.pairing_note_ja, pp.sort_order,
                   p.*,
                   c.slug AS category_slug, c.name_en AS category_name_en, c.name_ja AS category_name_ja
            FROM product_pairings pp
            JOIN products p ON pp.product_id = p.id
            JOIN categories c ON p.category_id = c.id
            WHERE pp.paired_product_id = ?
              AND pp.is_active = 1
              AND p.id NOT IN ({$placeholders})
              AND p.availability != 'sold_out'
              AND p.stock > 0
            ORDER BY pp.sort_order ASC, p.is_popular DESC, p.id ASC
            LIMIT {$neededRev}
        ";
        $revStmt = $pdo->prepare($revSql);
        $revStmt->execute(array_merge([$productId], $existingIds));
        $revRows = $revStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($revRows as $r) {
            $pairings[] = $r;
            $existingIds[] = (int)$r['id'];
        }
    }

    // 3. Tag-scored fallback ONLY if a product still has fewer than 3 explicit pairings (e.g. newly created product)
    if (count($pairings) < 3) {
        $needed = 3 - count($pairings);
        $placeholders = implode(',', array_fill(0, count($existingIds), '?'));
        $targetFilter = $isDrink ? "c.slug = 'cakes'" : "c.slug = 'drinks'";

        $fbSql = "
            SELECT NULL AS pairing_id, NULL AS custom_discount_percent, NULL AS bundle_discount_amount,
                   NULL AS pairing_note_en, NULL AS pairing_note_ja, 99 AS sort_order,
                   p.*,
                   c.slug AS category_slug, c.name_en AS category_name_en, c.name_ja AS category_name_ja
            FROM products p
            JOIN categories c ON p.category_id = c.id
            WHERE {$targetFilter}
              AND p.id NOT IN ({$placeholders})
              AND p.availability != 'sold_out'
              AND p.stock > 0
            ORDER BY p.is_popular DESC, p.stock DESC, p.id ASC
            LIMIT 20
        ";
        $fbStmt = $pdo->prepare($fbSql);
        $fbStmt->execute($existingIds);
        $candidates = $fbStmt->fetchAll(PDO::FETCH_ASSOC);

        // Score candidates by shared flavor tags so fallback is still flavor-relevant, not random
        $mainTokens = preg_split('/[\s,|\/]+/', strtolower($mainProduct['name_en'] . ' ' . ($mainProduct['tags'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
        $mainTokens = array_unique($mainTokens);
        usort($candidates, static function (array $a, array $b) use ($mainTokens): int {
            $tokA = preg_split('/[\s,|\/]+/', strtolower($a['name_en'] . ' ' . ($a['tags'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
            $tokB = preg_split('/[\s,|\/]+/', strtolower($b['name_en'] . ' ' . ($b['tags'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
            $scoreA = count(array_intersect($mainTokens, $tokA));
            $scoreB = count(array_intersect($mainTokens, $tokB));
            if ($scoreA !== $scoreB) return $scoreB <=> $scoreA;
            return ((int)$b['is_popular'] <=> (int)$a['is_popular']) ?: ((int)$a['id'] <=> (int)$b['id']);
        });

        $pairings = array_merge($pairings, array_slice($candidates, 0, $needed));
    }

    // Enrich each recommended item with Individual Pricing + Separate Bundle Info
    foreach ($pairings as &$item) {
        $item['pricing'] = getProductPricing($item);
        $customPct = ($item['custom_discount_percent'] !== null && $item['custom_discount_percent'] !== '')
            ? (int)$item['custom_discount_percent']
            : null;
        $fixedAmt = ($item['bundle_discount_amount'] !== null && $item['bundle_discount_amount'] !== '')
            ? (int)$item['bundle_discount_amount']
            : null;

        // Only explicit database pairing rows qualify for bundle discounts (never random fallbacks)
        if (!empty($item['pairing_id'])) {
            $bundle = computePairBundleDiscount($mainProduct, $item, $settings, $customPct, $fixedAmt);
        } else {
            $bundle = [
                'is_eligible' => false,
                'discount_percent' => 0,
                'discount_amount' => 0,
                'target_product_id' => null,
                'skipped_double_discount' => false,
                'combined_original' => getProductPricing($mainProduct)['original_price'] + $item['pricing']['original_price'],
                'combined_current' => getProductPricing($mainProduct)['current_price'] + $item['pricing']['current_price'],
                'bundle_total' => getProductPricing($mainProduct)['current_price'] + $item['pricing']['current_price'],
            ];
        }

        $item['bundle'] = $bundle;
        // Backward-compatible keys reflecting bundle savings when bought together
        $item['is_eligible_discount'] = $bundle['is_eligible'];
        $item['discount_percent'] = $bundle['discount_percent'];
        $item['discount_amount'] = $bundle['discount_amount'];
        $item['original_price'] = $item['pricing']['original_price'];
        $item['current_price'] = $item['pricing']['current_price'];
        $item['discounted_price'] = max(0, $item['pricing']['current_price'] - ($bundle['target_product_id'] === (int)$item['id'] ? $bundle['discount_amount'] : 0));
    }
    unset($item);

    return $pairings;
}

/**
 * Fetch curated Cake + Drink showcase sets for the homepage Complementary Pairings section.
 * Strictly picks in-stock cakes paired with in-stock drinks from `product_pairings`.
 */
function getShowcasePairingSets(PDO $pdo, int $limit = 3): array {
    $settings = getPairingSettings($pdo);
    $sql = "
        SELECT pp.id AS pairing_id, pp.custom_discount_percent, pp.bundle_discount_amount,
               pp.pairing_note_en, pp.pairing_note_ja,
               d.id AS d_id, d.name_en AS d_name_en, d.name_ja AS d_name_ja, d.price AS d_price,
               d.sale_price AS d_sale_price, d.is_special_offer AS d_is_special_offer,
               d.sale_starts_at AS d_sale_starts_at, d.sale_ends_at AS d_sale_ends_at,
               d.image AS d_image, d.stock AS d_stock, d.availability AS d_availability,
               cd.slug AS d_category_slug,
               b.id AS b_id, b.name_en AS b_name_en, b.name_ja AS b_name_ja, b.price AS b_price,
               b.sale_price AS b_sale_price, b.is_special_offer AS b_is_special_offer,
               b.sale_starts_at AS b_sale_starts_at, b.sale_ends_at AS b_sale_ends_at,
               b.image AS b_image, b.stock AS b_stock, b.availability AS b_availability,
               cb.slug AS b_category_slug
        FROM product_pairings pp
        JOIN products d ON pp.product_id = d.id
        JOIN categories cd ON d.category_id = cd.id
        JOIN products b ON pp.paired_product_id = b.id
        JOIN categories cb ON b.category_id = cb.id
        WHERE pp.is_active = 1
          AND cd.slug = 'cakes'
          AND cb.slug = 'drinks'
          AND d.availability != 'sold_out' AND d.stock > 0
          AND b.availability != 'sold_out' AND b.stock > 0
        ORDER BY pp.sort_order ASC, d.is_popular DESC, pp.id ASC
    ";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    $sets = [];
    $usedCakes = [];
    $usedDrinks = [];

    foreach ($rows as $row) {
        $dId = (int)$row['d_id'];
        $bId = (int)$row['b_id'];
        if (isset($usedCakes[$dId]) || isset($usedDrinks[$bId])) {
            continue;
        }

        $dessert = [
            'id' => $dId,
            'name_en' => $row['d_name_en'],
            'name_ja' => $row['d_name_ja'],
            'price' => (int)$row['d_price'],
            'sale_price' => $row['d_sale_price'],
            'is_special_offer' => (int)$row['d_is_special_offer'],
            'sale_starts_at' => $row['d_sale_starts_at'],
            'sale_ends_at' => $row['d_sale_ends_at'],
            'image' => $row['d_image'],
            'stock' => (int)$row['d_stock'],
            'availability' => $row['d_availability'],
            'category_slug' => $row['d_category_slug'],
        ];
        $dessert['pricing'] = getProductPricing($dessert);

        $drink = [
            'id' => $bId,
            'name_en' => $row['b_name_en'],
            'name_ja' => $row['b_name_ja'],
            'price' => (int)$row['b_price'],
            'sale_price' => $row['b_sale_price'],
            'is_special_offer' => (int)$row['b_is_special_offer'],
            'sale_starts_at' => $row['b_sale_starts_at'],
            'sale_ends_at' => $row['b_sale_ends_at'],
            'image' => $row['b_image'],
            'stock' => (int)$row['b_stock'],
            'availability' => $row['b_availability'],
            'category_slug' => $row['b_category_slug'],
        ];
        $drink['pricing'] = getProductPricing($drink);

        $customPct = ($row['custom_discount_percent'] !== null && $row['custom_discount_percent'] !== '')
            ? (int)$row['custom_discount_percent']
            : null;
        $fixedAmt = ($row['bundle_discount_amount'] !== null && $row['bundle_discount_amount'] !== '')
            ? (int)$row['bundle_discount_amount']
            : null;

        $bundle = computePairBundleDiscount($dessert, $drink, $settings, $customPct, $fixedAmt);
        if (!$bundle['is_eligible']) {
            continue;
        }

        $sets[] = [
            'dessert' => $dessert,
            'drink' => $drink,
            'bundle' => $bundle,
            'pairing_note_en' => $row['pairing_note_en'] ?? '',
            'pairing_note_ja' => $row['pairing_note_ja'] ?? '',
            'regular_total' => $bundle['combined_current'],
            'combo_total' => $bundle['bundle_total'],
            'savings' => $bundle['discount_amount'],
        ];
        $usedCakes[$dId] = true;
        $usedDrinks[$bId] = true;

        if (count($sets) >= $limit) {
            break;
        }
    }

    return $sets;
}

/**
 * Fetch top category-level recommendations with shared Individual Pricing.
 */
function getCategoryPairings(PDO $pdo, bool $isDrinkCategory, int $limit = 4): array {
    $filter = $isDrinkCategory ? "c.slug = 'cakes'" : "c.slug = 'drinks'";
    $sql = "
        SELECT p.*, c.slug AS category_slug, c.name_en AS category_name_en, c.name_ja AS category_name_ja
        FROM products p
        JOIN categories c ON p.category_id = c.id
        WHERE {$filter}
          AND p.availability != 'sold_out'
          AND p.stock > 0
        ORDER BY p.is_popular DESC, p.stock DESC, p.id ASC
        LIMIT ?
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($items as &$item) {
        $item['pricing'] = getProductPricing($item);
    }
    unset($item);

    return $items;
}

/**
 * Strictly evaluate active Pairing Bundle Discounts across ALL items currently in the cart.
 *
 * Guarantees:
 * - Bundle discount ONLY applies when BOTH paired products are currently in the cart.
 * - Buying only the cake OR only the drink results in ¥0 bundle discount.
 * - Removing either paired item removes the bundle discount automatically.
 * - Each cart unit can participate in at most ONE bundle (no duplicate bundle stacking).
 * - Never double-discounts an item already on an active Individual Product Sale.
 *
 * @param PDO   $pdo
 * @param array $cartItems Rows from cart_items joined with products + categories.slug
 * @return array{
 *   total_bundle_discount: int,
 *   applied_bundles: array,
 *   item_allocations: array<int, array>
 * }
 */
function evaluateCartBundles(PDO $pdo, array $cartItems): array {
    $settings = getPairingSettings($pdo);
    $result = [
        'total_bundle_discount' => 0,
        'applied_bundles' => [],
        'item_allocations' => [],
    ];

    if (!$settings['enabled'] || count($cartItems) < 2) {
        return $result;
    }

    // Group in-stock cart rows by product_id
    $productRows = [];
    $productData = [];
    $remainingQty = [];

    foreach ($cartItems as $row) {
        $pid = (int)$row['product_id'];
        $qty = max(1, (int)$row['quantity']);
        $isAvailable = ($row['availability'] !== 'sold_out' && (int)$row['stock'] > 0);
        if (!$isAvailable) {
            continue;
        }
        $productRows[$pid][] = $row;
        $productData[$pid] = $row;
        $remainingQty[$pid] = ($remainingQty[$pid] ?? 0) + $qty;
    }

    $presentIds = array_keys($remainingQty);
    if (count($presentIds) < 2) {
        return $result;
    }

    // Query all active pairing rules where BOTH products are present in the cart
    $ph = implode(',', array_fill(0, count($presentIds), '?'));
    $stmt = $pdo->prepare("
        SELECT product_id, paired_product_id, custom_discount_percent, bundle_discount_amount,
               pairing_note_en, pairing_note_ja
        FROM product_pairings
        WHERE is_active = 1
          AND product_id IN ({$ph})
          AND paired_product_id IN ({$ph})
    ");
    $stmt->execute(array_merge($presentIds, $presentIds));
    $rules = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($rules)) {
        return $result;
    }

    // Deduplicate unordered pairs {min(a,b), max(a,b)} and pick best valid rule per pair
    $uniquePairs = [];
    foreach ($rules as $rule) {
        $idA = (int)$rule['product_id'];
        $idB = (int)$rule['paired_product_id'];
        if ($idA === $idB || !isset($productData[$idA], $productData[$idB])) {
            continue;
        }

        // Enforce opposite-category pairing (dessert/cake <-> drink)
        $aIsDrink = (($productData[$idA]['category_slug'] ?? '') === 'drinks');
        $bIsDrink = (($productData[$idB]['category_slug'] ?? '') === 'drinks');
        if ($aIsDrink === $bIsDrink) {
            continue;
        }

        $cakeId = $aIsDrink ? $idB : $idA;
        $drinkId = $aIsDrink ? $idA : $idB;
        $pairKey = $cakeId . ':' . $drinkId;

        $customPct = ($rule['custom_discount_percent'] !== null && $rule['custom_discount_percent'] !== '')
            ? (int)$rule['custom_discount_percent']
            : null;
        $fixedAmt = ($rule['bundle_discount_amount'] !== null && $rule['bundle_discount_amount'] !== '')
            ? (int)$rule['bundle_discount_amount']
            : null;

        $calc = computePairBundleDiscount($productData[$cakeId], $productData[$drinkId], $settings, $customPct, $fixedAmt);
        if (!$calc['is_eligible'] || $calc['discount_amount'] <= 0) {
            continue;
        }

        if (!isset($uniquePairs[$pairKey]) || $calc['discount_amount'] > $uniquePairs[$pairKey]['calc']['discount_amount']) {
            $uniquePairs[$pairKey] = [
                'cake_id' => $cakeId,
                'drink_id' => $drinkId,
                'calc' => $calc,
                'note_en' => $rule['pairing_note_en'] ?? '',
                'note_ja' => $rule['pairing_note_ja'] ?? '',
            ];
        }
    }

    if (empty($uniquePairs)) {
        return $result;
    }

    // Sort candidate bundles by highest savings per set first (deterministic tie-break)
    $candidates = array_values($uniquePairs);
    usort($candidates, static function (array $a, array $b): int {
        $diff = $b['calc']['discount_amount'] <=> $a['calc']['discount_amount'];
        if ($diff !== 0) return $diff;
        return ($a['cake_id'] <=> $b['cake_id']) ?: ($a['drink_id'] <=> $b['drink_id']);
    });

    // Track remaining capacity per cart_items.id row for clean per-row discount allocation
    $rowRemaining = [];
    foreach ($cartItems as $row) {
        $rowRemaining[(int)$row['id']] = max(1, (int)$row['quantity']);
    }

    foreach ($candidates as $cand) {
        $cakeId = $cand['cake_id'];
        $drinkId = $cand['drink_id'];
        $sets = min($remainingQty[$cakeId] ?? 0, $remainingQty[$drinkId] ?? 0);
        if ($sets <= 0) {
            continue;
        }

        $remainingQty[$cakeId] -= $sets;
        $remainingQty[$drinkId] -= $sets;

        $unitDisc = (int)$cand['calc']['discount_amount'];
        $discPct = (int)$cand['calc']['discount_percent'];
        $targetPid = (int)$cand['calc']['target_product_id'];
        $partnerPid = ($targetPid === $drinkId) ? $cakeId : $drinkId;
        $totalBundleSavings = $sets * $unitDisc;

        $result['total_bundle_discount'] += $totalBundleSavings;
        $result['applied_bundles'][] = [
            'cake_id' => $cakeId,
            'cake_name_en' => $productData[$cakeId]['name_en'],
            'cake_name_ja' => $productData[$cakeId]['name_ja'],
            'drink_id' => $drinkId,
            'drink_name_en' => $productData[$drinkId]['name_en'],
            'drink_name_ja' => $productData[$drinkId]['name_ja'],
            'target_product_id' => $targetPid,
            'sets' => $sets,
            'unit_discount' => $unitDisc,
            'discount_percent' => $discPct,
            'total_discount' => $totalBundleSavings,
        ];

        // Allocate discount onto the target product's cart row(s) up to $sets units
        $toAllocate = $sets;
        foreach ($productRows[$targetPid] ?? [] as $tRow) {
            if ($toAllocate <= 0) break;
            $rowId = (int)$tRow['id'];
            $availInRow = $rowRemaining[$rowId] ?? 0;
            if ($availInRow <= 0) continue;

            $take = min($availInRow, $toAllocate);
            $rowRemaining[$rowId] -= $take;
            $toAllocate -= $take;

            if (!isset($result['item_allocations'][$rowId])) {
                $result['item_allocations'][$rowId] = [
                    'matched_qty' => 0,
                    'discount_total' => 0,
                    'discount_percent' => $discPct,
                    'unit_discount' => $unitDisc,
                    'partner_product_id' => $partnerPid,
                    'partner_name_en' => $productData[$partnerPid]['name_en'],
                    'partner_name_ja' => $productData[$partnerPid]['name_ja'],
                ];
            }
            $result['item_allocations'][$rowId]['matched_qty'] += $take;
            $result['item_allocations'][$rowId]['discount_total'] += ($take * $unitDisc);
        }
    }

    return $result;
}

/**
 * Synchronize cart_items pairing metadata against live strict bundle evaluation.
 * Ensures removing either product immediately clears pairing discounts in MySQL too.
 */
function revalidateCartPairingDiscounts(PDO $pdo, int $cartId): array {
    $stmt = $pdo->prepare("
        SELECT ci.*, p.name_en, p.name_ja, p.price, p.sale_price, p.is_special_offer,
               p.sale_starts_at, p.sale_ends_at, p.image, p.stock, p.availability,
               c.slug AS category_slug, c.name_en AS category_name_en, c.name_ja AS category_name_ja
        FROM cart_items ci
        JOIN products p ON ci.product_id = p.id
        JOIN categories c ON p.category_id = c.id
        WHERE ci.cart_id = ?
        ORDER BY ci.id DESC
    ");
    $stmt->execute([$cartId]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $bundleEval = evaluateCartBundles($pdo, $items);
    $upd = $pdo->prepare("UPDATE cart_items SET pairing_product_id = ?, discount_percent = ?, discount_amount = ? WHERE id = ?");

    foreach ($items as $row) {
        $rowId = (int)$row['id'];
        $alloc = $bundleEval['item_allocations'][$rowId] ?? null;

        $newPartnerId = $alloc ? (int)$alloc['partner_product_id'] : null;
        $newPct = $alloc ? (int)$alloc['discount_percent'] : 0;
        // Store exact total line bundle discount divided safely only if uniform; store unit_discount when matched_qty == quantity else 0 (canonical math always uses evaluateCartBundles())
        $newUnitAmt = ($alloc && (int)$alloc['matched_qty'] === (int)$row['quantity']) ? (int)$alloc['unit_discount'] : 0;

        $curPartnerId = $row['pairing_product_id'] !== null ? (int)$row['pairing_product_id'] : null;
        if ($curPartnerId !== $newPartnerId || (int)$row['discount_percent'] !== $newPct || (int)$row['discount_amount'] !== $newUnitAmt) {
            $upd->execute([$newPartnerId, $newPct, $newUnitAmt, $rowId]);
        }
    }

    return $bundleEval;
}

/**
 * Server-side validation helper when checking whether two products have an active pairing.
 */
function validatePairingEligibility(PDO $pdo, int $mainProductId, int $pairedProductId): array {
    $settings = getPairingSettings($pdo);

    $stmt = $pdo->prepare("
        SELECT p.*, c.slug AS category_slug
        FROM products p
        JOIN categories c ON p.category_id = c.id
        WHERE p.id IN (?, ?)
    ");
    $stmt->execute([$mainProductId, $pairedProductId]);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[(int)$r['id']] = $r;
    }

    if (!isset($rows[$mainProductId], $rows[$pairedProductId])) {
        return ['valid' => false, 'reason' => 'Product not found'];
    }

    $mainProd = $rows[$mainProductId];
    $pairedProd = $rows[$pairedProductId];

    if ($pairedProd['availability'] === 'sold_out' || (int)$pairedProd['stock'] <= 0) {
        return ['valid' => false, 'reason' => 'Product unavailable or out of stock'];
    }

    $pairStmt = $pdo->prepare("
        SELECT custom_discount_percent, bundle_discount_amount
        FROM product_pairings
        WHERE is_active = 1
          AND ((product_id = ? AND paired_product_id = ?) OR (product_id = ? AND paired_product_id = ?))
        LIMIT 1
    ");
    $pairStmt->execute([$mainProductId, $pairedProductId, $pairedProductId, $mainProductId]);
    $pairRule = $pairStmt->fetch(PDO::FETCH_ASSOC);

    $isPaired = (bool)$pairRule;
    $bundle = $isPaired
        ? computePairBundleDiscount(
            $mainProd,
            $pairedProd,
            $settings,
            $pairRule['custom_discount_percent'] !== null ? (int)$pairRule['custom_discount_percent'] : null,
            $pairRule['bundle_discount_amount'] !== null ? (int)$pairRule['bundle_discount_amount'] : null
        )
        : [
            'is_eligible' => false,
            'discount_percent' => 0,
            'discount_amount' => 0,
            'target_product_id' => null,
            'combined_original' => getProductPricing($mainProd)['original_price'] + getProductPricing($pairedProd)['original_price'],
            'combined_current' => getProductPricing($mainProd)['current_price'] + getProductPricing($pairedProd)['current_price'],
            'bundle_total' => getProductPricing($mainProd)['current_price'] + getProductPricing($pairedProd)['current_price'],
        ];

    $pairedPricing = getProductPricing($pairedProd);

    return [
        'valid' => true,
        'product' => $pairedProd,
        'is_paired' => $isPaired,
        'is_eligible' => $bundle['is_eligible'],
        'discount_percent' => $bundle['discount_percent'],
        'discount_amount' => $bundle['discount_amount'],
        'original_price' => $pairedPricing['original_price'],
        'current_price' => $pairedPricing['current_price'],
        'final_price' => max(0, $pairedPricing['current_price'] - ($bundle['target_product_id'] === $pairedProductId ? $bundle['discount_amount'] : 0)),
        'bundle' => $bundle,
    ];
}
