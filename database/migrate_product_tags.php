<?php
/**
 * Sweet Choice - Idempotent Product Tags Migration Script
 *
 * 1. Ensures `tags` and `product_tags` tables exist.
 * 2. Seeds the 16 default homepage Feeling (Step 1) and Flavor (Step 2) tags
 *    with bilingual EN/JA labels and `is_active = 1`.
 * 3. Parses all existing `products.tags` strings across mixed formats
 *    (comma-separated, pipe `|`, slash `/`, space-separated bilingual pairs,
 *    slash-separated multi-pairs), normalizes/deduplicates, and links every
 *    product in `product_tags` without losing data.
 * 4. Imported tags not originally active on the homepage start with
 *    `category = 'unassigned'` and `is_active = 0`.
 *
 * Run via CLI:
 *   php database/migrate_product_tags.php
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/tags.php';

$pdo = getDB();

// 1. Run schema SQL
$schemaSql = file_get_contents(__DIR__ . '/tags_refactor_migration.sql');
$statements = array_filter(array_map('trim', explode(';', $schemaSql)));
foreach ($statements as $sql) {
    if ($sql !== '') {
        $pdo->exec($sql);
    }
}

// 2. Seed default homepage tags (Step 1: feeling, Step 2: flavor)
$defaultTags = [
    // Step 1: Feeling
    ['slug' => 'happy',       'name_en' => 'Happy',       'name_ja' => '幸せ・嬉しい',       'category' => 'feeling', 'sort_order' => 10],
    ['slug' => 'sad',         'name_en' => 'Sad',         'name_ja' => '悲しい・憂鬱',       'category' => 'feeling', 'sort_order' => 20],
    ['slug' => 'stressed',    'name_en' => 'Stressed',    'name_ja' => 'ストレス・疲れ',     'category' => 'feeling', 'sort_order' => 30],
    ['slug' => 'tired',       'name_en' => 'Tired',       'name_ja' => 'お疲れ気味',         'category' => 'feeling', 'sort_order' => 40],
    ['slug' => 'romantic',    'name_en' => 'Romantic',    'name_ja' => 'ロマンチック',       'category' => 'feeling', 'sort_order' => 50],
    ['slug' => 'celebrating', 'name_en' => 'Celebrating', 'name_ja' => 'お祝い・記念日',     'category' => 'feeling', 'sort_order' => 60],
    ['slug' => 'relaxed',     'name_en' => 'Relaxed',     'name_ja' => 'のんびり・リラックス', 'category' => 'feeling', 'sort_order' => 70],
    ['slug' => 'energetic',   'name_en' => 'Energetic',   'name_ja' => '元気が欲しい',       'category' => 'feeling', 'sort_order' => 80],

    // Step 2: Flavor
    ['slug' => 'cake',            'name_en' => 'Cake',            'name_ja' => 'ケーキ',           'category' => 'flavor', 'sort_order' => 10],
    ['slug' => 'chocolate',       'name_en' => 'Chocolate',       'name_ja' => 'チョコレート',     'category' => 'flavor', 'sort_order' => 20],
    ['slug' => 'fruit',           'name_en' => 'Fruit',           'name_ja' => 'フルーツ・果実',   'category' => 'flavor', 'sort_order' => 30],
    ['slug' => 'creamy',          'name_en' => 'Creamy',          'name_ja' => '濃厚・クリーミー', 'category' => 'flavor', 'sort_order' => 40],
    ['slug' => 'cookie',          'name_en' => 'Cookie',          'name_ja' => '焼き菓子・クッキー', 'category' => 'flavor', 'sort_order' => 50],
    ['slug' => 'pudding',         'name_en' => 'Pudding',         'name_ja' => 'プリン',           'category' => 'flavor', 'sort_order' => 60],
    ['slug' => 'very_sweet',      'name_en' => 'Very Sweet',      'name_ja' => '甘め・濃厚な甘み', 'category' => 'flavor', 'sort_order' => 70],
    ['slug' => 'light_sweetness', 'name_en' => 'Light Sweetness', 'name_ja' => '甘さ控えめ・上品', 'category' => 'flavor', 'sort_order' => 80],
];

$seedStmt = $pdo->prepare("
    INSERT INTO tags (name_en, name_ja, slug, category, is_active, sort_order)
    VALUES (?, ?, ?, ?, 1, ?)
    ON DUPLICATE KEY UPDATE
        name_en = VALUES(name_en),
        name_ja = COALESCE(NULLIF(tags.name_ja, ''), VALUES(name_ja)),
        category = VALUES(category),
        sort_order = VALUES(sort_order)
");

foreach ($defaultTags as $dt) {
    $seedStmt->execute([$dt['name_en'], $dt['name_ja'], $dt['slug'], $dt['category'], $dt['sort_order']]);
}

/**
 * Parse a raw `products.tags` string into normalized ['name_en', 'name_ja', 'slug'] entries.
 */
function parseLegacyProductTags(string $raw): array {
    $raw = trim(str_replace(["\r\n", "\r"], "\n", $raw));
    if ($raw === '') {
        return [];
    }

    $results = [];

    // First split by comma or newline
    $chunks = preg_split('/[,\n]+/u', $raw);
    foreach ($chunks as $chunk) {
        $chunk = trim((string)$chunk);
        if ($chunk === '') {
            continue;
        }

        // Case A: Multi-pair string without commas, e.g.:
        //   "Buttery / バター風味 Floral / 花の香り Sweet / 甘い"
        //   "fruit/フルーツ / creamy/クリーミー / sweet/甘い"
        $pairPattern = '/([A-Za-z][A-Za-z0-9\s\-&\'+]*?)\s*[\/|]\s*([^\x00-\x7FA-Za-z\/|,]+)/u';
        if (preg_match_all($pairPattern, $chunk, $matches, PREG_SET_ORDER) && count($matches) >= 1) {
            $matchedFull = '';
            foreach ($matches as $m) {
                $en = trim($m[1]);
                $ja = trim($m[2]);
                // Clean any trailing slash or separator noise
                $en = trim(preg_replace('/^[\/|\s]+|[\/|\s]+$/u', '', $en));
                $ja = trim(preg_replace('/^[\/|\s]+|[\/|\s]+$/u', '', $ja));
                if ($en !== '') {
                    $results[] = [
                        'name_en' => formatTagNameEn($en),
                        'name_ja' => $ja !== '' ? $ja : null,
                        'slug'    => normalizeTagSlug($en),
                    ];
                }
                $matchedFull .= $m[0];
            }

            // Check if there is any remaining unmatched English token in the same chunk
            $remainder = trim((string)preg_replace($pairPattern, ' ', $chunk));
            $remainder = trim((string)preg_replace('/[\/|\s]+/u', ' ', $remainder));
            if ($remainder !== '' && preg_match('/[A-Za-z]/', $remainder)) {
                $results[] = [
                    'name_en' => formatTagNameEn($remainder),
                    'name_ja' => null,
                    'slug'    => normalizeTagSlug($remainder),
                ];
            }
            continue;
        }

        // Case B: Leading slash with Japanese only (e.g. "/甘い")
        if (preg_match('/^[\/|]\s*(.+)$/u', $chunk, $m)) {
            $jaOnly = trim($m[1]);
            $knownJaMap = [
                '甘い' => ['Sweet', 'sweet'],
                'さっぱり' => ['Light', 'light'],
                'クリーミー' => ['Creamy', 'creamy'],
                'チョコレート' => ['Chocolate', 'chocolate'],
                'フルーツ' => ['Fruit', 'fruit'],
            ];
            if (isset($knownJaMap[$jaOnly])) {
                $results[] = [
                    'name_en' => $knownJaMap[$jaOnly][0],
                    'name_ja' => $jaOnly,
                    'slug'    => $knownJaMap[$jaOnly][1],
                ];
            } elseif ($jaOnly !== '') {
                $results[] = [
                    'name_en' => $jaOnly,
                    'name_ja' => $jaOnly,
                    'slug'    => normalizeTagSlug($jaOnly),
                ];
            }
            continue;
        }

        // Case C: Simple English or Japanese single token
        $clean = trim($chunk, " \t\n\r\0\x0B/|");
        if ($clean === '') {
            continue;
        }

        if (preg_match('/^[^\x00-\x7F]+$/u', $clean)) {
            $results[] = [
                'name_en' => $clean,
                'name_ja' => $clean,
                'slug'    => normalizeTagSlug($clean),
            ];
        } else {
            $results[] = [
                'name_en' => formatTagNameEn($clean),
                'name_ja' => null,
                'slug'    => normalizeTagSlug($clean),
            ];
        }
    }

    // Deduplicate within the same product by slug
    $unique = [];
    foreach ($results as $item) {
        if ($item['slug'] === '') {
            continue;
        }
        $slug = $item['slug'];
        if (!isset($unique[$slug])) {
            $unique[$slug] = $item;
        } elseif (empty($unique[$slug]['name_ja']) && !empty($item['name_ja'])) {
            $unique[$slug]['name_ja'] = $item['name_ja'];
        }
    }

    return array_values($unique);
}

// Map legacy synonym slugs to seeded default homepage tags so existing products
// remain linked to the default homepage Step 1 & Step 2 pills cleanly.
$legacyCanonicalLinks = [
    'celebration' => 'celebrating',
    'energy'      => 'energetic',
    'relaxing'    => 'relaxed',
    'happiness'   => 'happy',
    'fruity'      => 'fruit',
    'comfort'     => 'stressed', // Legacy DessertRecommender mapped 'stressed' & 'sad' to 'comfort'
];

// Build lookup cache of existing tags
$tagCache = [];
foreach ($pdo->query("SELECT id, slug, name_ja FROM tags")->fetchAll() as $row) {
    $tagCache[$row['slug']] = [
        'id' => (int)$row['id'],
        'name_ja' => $row['name_ja'],
    ];
}

$insertTagStmt = $pdo->prepare("
    INSERT INTO tags (name_en, name_ja, slug, category, is_active, sort_order)
    VALUES (?, ?, ?, 'unassigned', 0, 100)
");
$updateJaStmt = $pdo->prepare("UPDATE tags SET name_ja = ? WHERE id = ? AND (name_ja IS NULL OR name_ja = '')");
$linkStmt = $pdo->prepare("INSERT IGNORE INTO product_tags (product_id, tag_id) VALUES (?, ?)");

$products = $pdo->query("SELECT id, name_en, tags FROM products ORDER BY id ASC")->fetchAll();
$productsProcessed = 0;
$linksCreated = 0;
$newTagsCreated = 0;

foreach ($products as $prod) {
    $parsed = parseLegacyProductTags((string)($prod['tags'] ?? ''));
    if (empty($parsed)) {
        continue;
    }
    $productsProcessed++;

    foreach ($parsed as $t) {
        $slug = $t['slug'];
        if (!isset($tagCache[$slug])) {
            $insertTagStmt->execute([$t['name_en'], $t['name_ja'], $slug]);
            $newId = (int)$pdo->lastInsertId();
            $tagCache[$slug] = ['id' => $newId, 'name_ja' => $t['name_ja']];
            $newTagsCreated++;
        } else {
            // Backfill Japanese label if missing
            if (empty($tagCache[$slug]['name_ja']) && !empty($t['name_ja'])) {
                $updateJaStmt->execute([$t['name_ja'], $tagCache[$slug]['id']]);
                $tagCache[$slug]['name_ja'] = $t['name_ja'];
            }
        }

        $linkStmt->execute([(int)$prod['id'], $tagCache[$slug]['id']]);
        if ($linkStmt->rowCount() > 0) {
            $linksCreated++;
        }

        // Also link legacy canonical homepage default tag if applicable
        if (isset($legacyCanonicalLinks[$slug]) && isset($tagCache[$legacyCanonicalLinks[$slug]])) {
            $canonId = $tagCache[$legacyCanonicalLinks[$slug]]['id'];
            $linkStmt->execute([(int)$prod['id'], $canonId]);
            if ($linkStmt->rowCount() > 0) {
                $linksCreated++;
            }
        }
        // Special case: legacy 'comfort' also served 'sad'
        if ($slug === 'comfort' && isset($tagCache['sad'])) {
            $linkStmt->execute([(int)$prod['id'], $tagCache['sad']['id']]);
            if ($linkStmt->rowCount() > 0) {
                $linksCreated++;
            }
        }
        // Special case: legacy 'sweet' served 'very_sweet', 'light' served 'light_sweetness'
        if ($slug === 'sweet' && isset($tagCache['very_sweet'])) {
            $linkStmt->execute([(int)$prod['id'], $tagCache['very_sweet']['id']]);
            if ($linkStmt->rowCount() > 0) {
                $linksCreated++;
            }
        }
        if ($slug === 'light' && isset($tagCache['light_sweetness'])) {
            $linkStmt->execute([(int)$prod['id'], $tagCache['light_sweetness']['id']]);
            if ($linkStmt->rowCount() > 0) {
                $linksCreated++;
            }
        }
        // Special case: legacy 'energy' also served 'tired'
        if ($slug === 'energy' && isset($tagCache['tired'])) {
            $linkStmt->execute([(int)$prod['id'], $tagCache['tired']['id']]);
            if ($linkStmt->rowCount() > 0) {
                $linksCreated++;
            }
        }
    }
}

// Output summary
$totalTags = (int)$pdo->query("SELECT COUNT(*) FROM tags")->fetchColumn();
$activeTags = (int)$pdo->query("SELECT COUNT(*) FROM tags WHERE is_active = 1")->fetchColumn();
$unassignedTags = (int)$pdo->query("SELECT COUNT(*) FROM tags WHERE category = 'unassigned'")->fetchColumn();
$totalLinks = (int)$pdo->query("SELECT COUNT(*) FROM product_tags")->fetchColumn();

echo "=== Sweet Choice Tags Migration Complete ===\n";
echo "Products processed: {$productsProcessed}\n";
echo "New imported tags created: {$newTagsCreated}\n";
echo "New product_tags links created: {$linksCreated}\n";
echo "Total tags in DB: {$totalTags} (Active: {$activeTags}, Unassigned: {$unassignedTags})\n";
echo "Total product_tags links in DB: {$totalLinks}\n\n";

echo "Default Homepage Tags Active Product Counts:\n";
foreach (getAllTagsWithCounts($pdo) as $row) {
    if ($row['category'] !== 'unassigned') {
        echo sprintf(
            "  [%-7s] %-16s | %-30s | active=%d | in-stock=%d (total=%d)\n",
            $row['category'],
            $row['slug'],
            formatTagBilingualLabel($row),
            (int)$row['is_active'],
            (int)$row['active_product_count'],
            (int)$row['total_product_count']
        );
    }
}
