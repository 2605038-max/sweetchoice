<?php
/**
 * Sweet Choice - Central Recommendation Tags Service
 * Manages bilingual tags, active in-stock product counts, admin guardrails,
 * tag merging, and product_tags synchronization.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/language.php';

/**
 * Normalize a tag string into a clean lowercase slug key.
 */
function normalizeTagSlug(string $text): string {
    $text = trim(mb_strtolower($text, 'UTF-8'));
    // Replace non-alphanumeric ASCII characters with underscores
    $slug = preg_replace('/[^a-z0-9]+/', '_', $text);
    $slug = trim((string)$slug, '_');

    // Fallback for purely Japanese/non-ASCII tags
    if ($slug === '' && $text !== '') {
        $slug = 'tag_' . substr(md5($text), 0, 10);
    }

    return substr($slug, 0, 120);
}

/**
 * Format an English tag label nicely (Title Case when input is all-lowercase).
 */
function formatTagNameEn(string $raw): string {
    $clean = preg_replace('/\s+/', ' ', trim($raw));
    $clean = str_replace('_', ' ', (string)$clean);
    if ($clean === '') {
        return '';
    }
    if ($clean === strtolower($clean)) {
        return ucwords($clean);
    }
    return $clean;
}

/**
 * Format a bilingual tag label for admin UI (`Name EN / Name JA`).
 */
function formatTagBilingualLabel(array $tag): string {
    $en = trim((string)($tag['name_en'] ?? ''));
    $ja = trim((string)($tag['name_ja'] ?? ''));
    if ($ja !== '' && $ja !== $en) {
        return $en . ' / ' . $ja;
    }
    return $en !== '' ? $en : $ja;
}

/**
 * Get localized tag label for customer storefront based on active site language.
 */
function getLocalizedTagName(array $tag): string {
    if (isJapanese() && !empty($tag['name_ja'])) {
        return (string)$tag['name_ja'];
    }
    return (string)($tag['name_en'] ?? $tag['name_ja'] ?? $tag['slug'] ?? '');
}

/**
 * Check if the `tags` and `product_tags` tables exist.
 */
function tagsTablesExist(PDO $pdo): bool {
    static $exists = null;
    if ($exists !== null) {
        return $exists;
    }
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE 'tags'");
        $hasTags = (bool)$stmt->fetchColumn();
        $stmt2 = $pdo->query("SHOW TABLES LIKE 'product_tags'");
        $hasPivot = (bool)$stmt2->fetchColumn();
        $exists = $hasTags && $hasPivot;
    } catch (Throwable $e) {
        $exists = false;
    }
    return $exists;
}

/**
 * Fetch all tags with their live active (in-stock, non-sold-out) and total product counts.
 */
function getAllTagsWithCounts(PDO $pdo, ?string $categoryFilter = null): array {
    if (!tagsTablesExist($pdo)) {
        return [];
    }

    $where = '';
    $params = [];
    if ($categoryFilter !== null && in_array($categoryFilter, ['feeling', 'flavor', 'unassigned'], true)) {
        $where = 'WHERE t.category = ?';
        $params[] = $categoryFilter;
    }

    $sql = "
        SELECT
            t.*,
            COUNT(DISTINCT CASE
                WHEN p.id IS NOT NULL AND p.availability != 'sold_out' AND p.stock > 0
                THEN p.id
            END) AS active_product_count,
            COUNT(DISTINCT p.id) AS total_product_count
        FROM tags t
        LEFT JOIN product_tags pt ON pt.tag_id = t.id
        LEFT JOIN products p ON p.id = pt.product_id
        {$where}
        GROUP BY t.id
        ORDER BY
            FIELD(t.category, 'feeling', 'flavor', 'unassigned'),
            t.is_active DESC,
            t.sort_order ASC,
            t.name_en ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Fetch active homepage tags for a given category ('feeling' or 'flavor')
 * that have at least one active, in-stock product linked.
 */
function getActiveHomepageTags(PDO $pdo, string $category): array {
    if (!tagsTablesExist($pdo) || !in_array($category, ['feeling', 'flavor'], true)) {
        return [];
    }

    $sql = "
        SELECT
            t.*,
            COUNT(DISTINCT p.id) AS active_product_count
        FROM tags t
        INNER JOIN product_tags pt ON pt.tag_id = t.id
        INNER JOIN products p
            ON p.id = pt.product_id
            AND p.availability != 'sold_out'
            AND p.stock > 0
        WHERE t.category = ?
          AND t.is_active = 1
        GROUP BY t.id
        HAVING active_product_count > 0
        ORDER BY t.sort_order ASC, t.name_en ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$category]);
    return $stmt->fetchAll();
}

/**
 * Fetch a single tag with its active in-stock product count.
 */
function getTagWithCountById(PDO $pdo, int $tagId): ?array {
    $stmt = $pdo->prepare("
        SELECT
            t.*,
            COUNT(DISTINCT CASE
                WHEN p.id IS NOT NULL AND p.availability != 'sold_out' AND p.stock > 0
                THEN p.id
            END) AS active_product_count
        FROM tags t
        LEFT JOIN product_tags pt ON pt.tag_id = t.id
        LEFT JOIN products p ON p.id = pt.product_id
        WHERE t.id = ?
        GROUP BY t.id
    ");
    $stmt->execute([$tagId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Fetch a tag by slug.
 */
function getTagBySlug(PDO $pdo, string $slug): ?array {
    if (!tagsTablesExist($pdo)) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT * FROM tags WHERE slug = ? LIMIT 1");
    $stmt->execute([normalizeTagSlug($slug)]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Create a new tag (always defaults to is_active = 0 for safety).
 * Returns ['success' => bool, 'tag' => array|null, 'error' => string|null, 'existed' => bool].
 */
function createTag(PDO $pdo, string $nameEn, ?string $nameJa, string $category = 'unassigned', int $isActive = 0): array {
    $nameEn = formatTagNameEn($nameEn);
    $nameJa = $nameJa !== null ? trim($nameJa) : null;
    if ($nameJa === '') {
        $nameJa = null;
    }

    if ($nameEn === '') {
        return ['success' => false, 'tag' => null, 'error' => 'English tag name is required.', 'existed' => false];
    }

    if (!in_array($category, ['feeling', 'flavor', 'unassigned'], true)) {
        $category = 'unassigned';
    }

    $slug = normalizeTagSlug($nameEn);
    if ($slug === '') {
        return ['success' => false, 'tag' => null, 'error' => 'Could not generate a valid slug for this tag.', 'existed' => false];
    }

    // Check if slug already exists
    $existing = $pdo->prepare("SELECT * FROM tags WHERE slug = ? LIMIT 1");
    $existing->execute([$slug]);
    $found = $existing->fetch();
    if ($found) {
        // Fill in missing Japanese name if provided
        if (empty($found['name_ja']) && $nameJa !== null) {
            $pdo->prepare("UPDATE tags SET name_ja = ? WHERE id = ?")->execute([$nameJa, $found['id']]);
            $found['name_ja'] = $nameJa;
        }
        return ['success' => true, 'tag' => $found, 'error' => null, 'existed' => true];
    }

    // Never allow a newly created tag with 0 products or unassigned category to start active
    $safeActive = ($isActive && $category !== 'unassigned') ? 0 : 0;

    $stmt = $pdo->prepare("
        INSERT INTO tags (name_en, name_ja, slug, category, is_active, sort_order)
        VALUES (?, ?, ?, ?, ?, 100)
    ");
    $stmt->execute([$nameEn, $nameJa, $slug, $category, $safeActive]);
    $newId = (int)$pdo->lastInsertId();

    $tag = getTagWithCountById($pdo, $newId);
    return ['success' => true, 'tag' => $tag, 'error' => null, 'existed' => false];
}

/**
 * Update a tag's category. Automatically turns is_active OFF if moved to 'unassigned'.
 */
function updateTagCategory(PDO $pdo, int $tagId, string $category): array {
    if (!in_array($category, ['feeling', 'flavor', 'unassigned'], true)) {
        return ['success' => false, 'error' => 'Invalid tag category.'];
    }

    $tag = getTagWithCountById($pdo, $tagId);
    if (!$tag) {
        return ['success' => false, 'error' => 'Tag not found.'];
    }

    $newActive = ($category === 'unassigned') ? 0 : (int)$tag['is_active'];
    $stmt = $pdo->prepare("UPDATE tags SET category = ?, is_active = ? WHERE id = ?");
    $stmt->execute([$category, $newActive, $tagId]);

    return [
        'success' => true,
        'tag' => getTagWithCountById($pdo, $tagId),
        'auto_deactivated' => ($category === 'unassigned' && (int)$tag['is_active'] === 1)
    ];
}

/**
 * Toggle a tag's homepage visibility with strict server-side guardrails:
 * - Cannot turn ON if category === 'unassigned'
 * - Cannot turn ON if active_product_count === 0
 */
function updateTagVisibility(PDO $pdo, int $tagId, bool $isActive): array {
    $tag = getTagWithCountById($pdo, $tagId);
    if (!$tag) {
        return ['success' => false, 'error' => 'Tag not found.'];
    }

    if ($isActive) {
        if ($tag['category'] === 'unassigned') {
            return [
                'success' => false,
                'error' => 'Assign this tag to Feeling or Flavor before enabling it on the homepage.'
            ];
        }
        if ((int)$tag['active_product_count'] <= 0) {
            return [
                'success' => false,
                'error' => 'Cannot enable a tag with 0 active in-stock products.'
            ];
        }
    }

    $stmt = $pdo->prepare("UPDATE tags SET is_active = ? WHERE id = ?");
    $stmt->execute([$isActive ? 1 : 0, $tagId]);

    return ['success' => true, 'tag' => getTagWithCountById($pdo, $tagId)];
}

/**
 * Update a tag's English and Japanese display names.
 */
function updateTagNames(PDO $pdo, int $tagId, string $nameEn, ?string $nameJa): array {
    $nameEn = formatTagNameEn($nameEn);
    $nameJa = $nameJa !== null ? trim($nameJa) : null;
    if ($nameJa === '') {
        $nameJa = null;
    }
    if ($nameEn === '') {
        return ['success' => false, 'error' => 'English name cannot be empty.'];
    }

    $stmt = $pdo->prepare("UPDATE tags SET name_en = ?, name_ja = ? WHERE id = ?");
    $stmt->execute([$nameEn, $nameJa, $tagId]);

    return ['success' => true, 'tag' => getTagWithCountById($pdo, $tagId)];
}

/**
 * Merge a source (duplicate/typo) tag into a target canonical tag.
 * Reassigns all product links without duplicates, preserves Japanese label if target lacks one,
 * syncs legacy products.tags strings, and deletes the source tag.
 */
function mergeTags(PDO $pdo, int $sourceTagId, int $targetTagId): array {
    if ($sourceTagId <= 0 || $targetTagId <= 0 || $sourceTagId === $targetTagId) {
        return ['success' => false, 'error' => 'Please select two different tags to merge.'];
    }

    $source = getTagWithCountById($pdo, $sourceTagId);
    $target = getTagWithCountById($pdo, $targetTagId);

    if (!$source || !$target) {
        return ['success' => false, 'error' => 'Source or target tag was not found.'];
    }

    $pdo->beginTransaction();
    try {
        // Track affected products so we can sync their legacy products.tags text column
        $affectedStmt = $pdo->prepare("SELECT product_id FROM product_tags WHERE tag_id = ?");
        $affectedStmt->execute([$sourceTagId]);
        $affectedProductIds = $affectedStmt->fetchAll(PDO::FETCH_COLUMN);

        // Link all source products to target tag (ignoring duplicates)
        $moveStmt = $pdo->prepare("
            INSERT IGNORE INTO product_tags (product_id, tag_id)
            SELECT product_id, ? FROM product_tags WHERE tag_id = ?
        ");
        $moveStmt->execute([$targetTagId, $sourceTagId]);

        // Preserve Japanese label on target if target doesn't have one yet
        if (empty($target['name_ja']) && !empty($source['name_ja'])) {
            $pdo->prepare("UPDATE tags SET name_ja = ? WHERE id = ?")
                ->execute([$source['name_ja'], $targetTagId]);
        }

        // Delete the source tag (ON DELETE CASCADE cleans up product_tags rows for source)
        $pdo->prepare("DELETE FROM tags WHERE id = ?")->execute([$sourceTagId]);

        // Refresh legacy products.tags column for affected products
        foreach ($affectedProductIds as $pid) {
            syncLegacyProductTagsColumn($pdo, (int)$pid);
        }

        $pdo->commit();

        return [
            'success' => true,
            'moved_products' => count($affectedProductIds),
            'source_label' => formatTagBilingualLabel($source),
            'target_label' => formatTagBilingualLabel($target)
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['success' => false, 'error' => 'Merge failed: ' . $e->getMessage()];
    }
}

/**
 * Get array of tag IDs currently linked to a product.
 */
function getProductTagIds(PDO $pdo, int $productId): array {
    if (!tagsTablesExist($pdo) || $productId <= 0) {
        return [];
    }
    $stmt = $pdo->prepare("SELECT tag_id FROM product_tags WHERE product_id = ?");
    $stmt->execute([$productId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Sync product_tags pivot table for a product and keep products.tags column updated.
 */
function syncProductTags(PDO $pdo, int $productId, array $tagIds): void {
    if (!tagsTablesExist($pdo) || $productId <= 0) {
        return;
    }

    $cleanIds = array_values(array_unique(array_filter(array_map('intval', $tagIds), fn($id) => $id > 0)));

    $pdo->prepare("DELETE FROM product_tags WHERE product_id = ?")->execute([$productId]);

    if (!empty($cleanIds)) {
        // Verify valid tag IDs exist
        $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
        $validStmt = $pdo->prepare("SELECT id FROM tags WHERE id IN ({$placeholders})");
        $validStmt->execute($cleanIds);
        $validIds = array_map('intval', $validStmt->fetchAll(PDO::FETCH_COLUMN));

        $ins = $pdo->prepare("INSERT IGNORE INTO product_tags (product_id, tag_id) VALUES (?, ?)");
        foreach ($validIds as $tid) {
            $ins->execute([$productId, $tid]);
        }
    }

    syncLegacyProductTagsColumn($pdo, $productId);
}

/**
 * Keep the legacy `products.tags` varchar column in sync with `product_tags` slugs.
 */
function syncLegacyProductTagsColumn(PDO $pdo, int $productId): void {
    $stmt = $pdo->prepare("
        SELECT t.slug
        FROM tags t
        INNER JOIN product_tags pt ON pt.tag_id = t.id
        WHERE pt.product_id = ?
        ORDER BY FIELD(t.category, 'feeling', 'flavor', 'unassigned'), t.name_en ASC
    ");
    $stmt->execute([$productId]);
    $slugs = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $csv = substr(implode(', ', $slugs), 0, 255);

    $pdo->prepare("UPDATE products SET tags = ? WHERE id = ?")->execute([$csv, $productId]);
}

/**
 * Fetch all products assigned to a specific tag, joined with their category.
 */
function getProductsByTagId(PDO $pdo, int $tagId): array {
    if (!tagsTablesExist($pdo) || $tagId <= 0) {
        return [];
    }

    $stmt = $pdo->prepare("
        SELECT
            p.id,
            p.name_en,
            p.name_ja,
            p.image,
            p.price,
            p.stock,
            p.availability,
            c.name_en AS category_name_en,
            c.name_ja AS category_name_ja
        FROM product_tags pt
        INNER JOIN products p ON p.id = pt.product_id
        LEFT JOIN categories c ON c.id = p.category_id
        WHERE pt.tag_id = ?
        ORDER BY
            (p.availability != 'sold_out' AND p.stock > 0) DESC,
            p.name_en ASC
    ");
    $stmt->execute([$tagId]);
    return $stmt->fetchAll();
}

/**
 * Fetch all products NOT currently assigned to a specific tag.
 */
function getUnassignedProductsForTag(PDO $pdo, int $tagId): array {
    if (!tagsTablesExist($pdo) || $tagId <= 0) {
        return [];
    }

    $stmt = $pdo->prepare("
        SELECT
            p.id,
            p.name_en,
            p.name_ja,
            p.stock,
            p.availability,
            c.name_en AS category_name_en
        FROM products p
        LEFT JOIN categories c ON c.id = p.category_id
        WHERE NOT EXISTS (
            SELECT 1 FROM product_tags pt
            WHERE pt.product_id = p.id AND pt.tag_id = ?
        )
        ORDER BY c.name_en ASC, p.name_en ASC
    ");
    $stmt->execute([$tagId]);
    return $stmt->fetchAll();
}

/**
 * Assign an existing tag to an existing product without duplicating records
 * or altering the tag's homepage visibility setting.
 */
function assignTagToProduct(PDO $pdo, int $tagId, int $productId): array {
    if ($tagId <= 0 || $productId <= 0) {
        return ['success' => false, 'error' => 'Please select a valid product and tag.'];
    }

    $tag = getTagWithCountById($pdo, $tagId);
    if (!$tag) {
        return ['success' => false, 'error' => 'Tag not found.'];
    }

    $prodStmt = $pdo->prepare("SELECT id, name_en FROM products WHERE id = ? LIMIT 1");
    $prodStmt->execute([$productId]);
    $product = $prodStmt->fetch();
    if (!$product) {
        return ['success' => false, 'error' => 'Product not found.'];
    }

    $ins = $pdo->prepare("INSERT IGNORE INTO product_tags (product_id, tag_id) VALUES (?, ?)");
    $ins->execute([$productId, $tagId]);
    $added = $ins->rowCount() > 0;

    syncLegacyProductTagsColumn($pdo, $productId);

    return [
        'success' => true,
        'added' => $added,
        'product_name' => $product['name_en'],
        'tag_label' => formatTagBilingualLabel($tag),
    ];
}

/**
 * Remove a tag assignment from a product.
 * Deletes only the `product_tags` link — never deletes the product or changes tag visibility.
 */
function removeTagFromProduct(PDO $pdo, int $tagId, int $productId): array {
    if ($tagId <= 0 || $productId <= 0) {
        return ['success' => false, 'error' => 'Invalid tag or product ID.'];
    }

    $prodStmt = $pdo->prepare("SELECT id, name_en FROM products WHERE id = ? LIMIT 1");
    $prodStmt->execute([$productId]);
    $product = $prodStmt->fetch();

    $del = $pdo->prepare("DELETE FROM product_tags WHERE product_id = ? AND tag_id = ?");
    $del->execute([$productId, $tagId]);

    if ($product) {
        syncLegacyProductTagsColumn($pdo, $productId);
    }

    return [
        'success' => true,
        'removed' => $del->rowCount() > 0,
        'product_name' => $product ? $product['name_en'] : ('#' . $productId),
    ];
}
