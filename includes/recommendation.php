<?php
/**
 * Sweet Choice - AI Dessert Recommendation Engine
 * Matches customer's selected Feeling (Step 1) and Flavor (Step 2) tags
 * using the central `tags` and `product_tags` tables.
 *
 * Matching logic:
 *   1. Prioritize active, in-stock products matching BOTH selected tags (AND).
 *   2. If 0 products match both, fall back to products matching EITHER selected tag (OR),
 *      marked with `match_type = 'close'` so the UI clearly labels them as close matches.
 *   3. Final safety fallback to popular in-stock items if no tag matches exist at all.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/language.php';
require_once __DIR__ . '/tags.php';

class DessertRecommender {
    protected PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    /**
     * Recommend desserts based on Feeling (mood) and Flavor (taste) slugs.
     *
     * @param string $mood
     * @param string $taste
     * @param int $limit
     * @return array
     */
    public function getRecommendations(string $mood, string $taste, int $limit = 3): array {
        $feelingSlug = normalizeTagSlug($mood);
        $flavorSlug = normalizeTagSlug($taste);

        if (!tagsTablesExist($this->pdo)) {
            return $this->getLegacyRecommendations($feelingSlug, $flavorSlug, $limit);
        }

        $ranked = $this->rankProducts($feelingSlug, $flavorSlug);

        if (!empty($ranked['exact'])) {
            return array_slice($ranked['exact'], 0, $limit);
        }

        if (!empty($ranked['close'])) {
            return array_slice($ranked['close'], 0, $limit);
        }

        return array_slice($ranked['fallback'], 0, $limit);
    }

    /**
     * Return ALL products related to the selected Feeling and Flavor, using the same
     * ranking as getRecommendations(): exact (AND) matches first, then close (OR) matches.
     * Unrelated products are excluded. The top-3 result of getRecommendations() is always
     * the leading part of this list.
     *
     * @param string $mood
     * @param string $taste
     * @param int $fallbackLimit Used only when no related product exists at all (mirrors the initial view)
     * @return array
     */
    public function getAllRecommendations(string $mood, string $taste, int $fallbackLimit = 3): array {
        $feelingSlug = normalizeTagSlug($mood);
        $flavorSlug = normalizeTagSlug($taste);

        if (!tagsTablesExist($this->pdo)) {
            return $this->getLegacyRecommendations($feelingSlug, $flavorSlug, $fallbackLimit);
        }

        $ranked = $this->rankProducts($feelingSlug, $flavorSlug);
        $related = array_merge($ranked['exact'], $ranked['close']);

        if (empty($related)) {
            // No related products: keep the same safe fallback shown in the initial view
            return array_slice($ranked['fallback'], 0, $fallbackLimit);
        }

        // Guard against duplicates
        $unique = [];
        foreach ($related as $prod) {
            $unique[(int)$prod['id']] = $unique[(int)$prod['id']] ?? $prod;
        }
        return array_values($unique);
    }

    /**
     * Shared matching & ranking logic: score active in-stock products against the selected
     * tags and return them grouped into sorted 'exact', 'close', and 'fallback' tiers.
     */
    protected function rankProducts(string $feelingSlug, string $flavorSlug): array {
        // Fetch active, in-stock products with their attached tag slugs
        $stmt = $this->pdo->query("
            SELECT
                p.*,
                c.name_en AS category_name_en,
                c.name_ja AS category_name_ja,
                GROUP_CONCAT(DISTINCT t.slug ORDER BY t.slug SEPARATOR ',') AS tag_slugs
            FROM products p
            INNER JOIN categories c ON p.category_id = c.id
            LEFT JOIN product_tags pt ON pt.product_id = p.id
            LEFT JOIN tags t ON t.id = pt.tag_id
            WHERE p.availability != 'sold_out'
              AND p.stock > 0
            GROUP BY p.id
            ORDER BY p.is_popular DESC, p.id ASC
        ");
        $products = $stmt->fetchAll();

        $exactMatches = [];
        $closeMatches = [];
        $fallbackPool = [];

        foreach ($products as $prod) {
            $slugs = array_filter(array_map('trim', explode(',', (string)($prod['tag_slugs'] ?? ''))));
            $hasFeeling = $feelingSlug !== '' && in_array($feelingSlug, $slugs, true);
            $hasFlavor = $flavorSlug !== '' && in_array($flavorSlug, $slugs, true);

            $score = 0;
            if ($hasFeeling) {
                $score += 5;
            }
            if ($hasFlavor) {
                $score += 5;
            }
            if (!empty($prod['is_popular'])) {
                $score += 1;
            }

            if ($hasFeeling && $hasFlavor) {
                $prod['match_type'] = 'exact';
                $prod['recommendation_score'] = $score + 10;
                $exactMatches[] = $prod;
            } elseif ($hasFeeling || $hasFlavor) {
                $prod['match_type'] = 'close';
                // Slightly prefer flavor match when breaking ties among OR matches
                $prod['recommendation_score'] = $score + ($hasFlavor ? 2 : 1);
                $closeMatches[] = $prod;
            } else {
                $prod['match_type'] = 'close';
                $prod['recommendation_score'] = $score;
                $fallbackPool[] = $prod;
            }
        }

        $sorter = function (array $a, array $b): int {
            $cmp = $b['recommendation_score'] <=> $a['recommendation_score'];
            if ($cmp !== 0) {
                return $cmp;
            }
            return ((int)$b['is_popular']) <=> ((int)$a['is_popular']);
        };

        usort($exactMatches, $sorter);
        usort($closeMatches, $sorter);
        usort($fallbackPool, $sorter);

        return [
            'exact' => $exactMatches,
            'close' => $closeMatches,
            'fallback' => $fallbackPool,
        ];
    }

    /**
     * Safe legacy fallback if `tags` / `product_tags` tables are not yet migrated.
     */
    protected function getLegacyRecommendations(string $mood, string $taste, int $limit): array {
        $stmt = $this->pdo->query("
            SELECT p.*, c.name_en AS category_name_en, c.name_ja AS category_name_ja
            FROM products p
            JOIN categories c ON p.category_id = c.id
            WHERE p.availability != 'sold_out' AND p.stock > 0
            ORDER BY p.is_popular DESC, p.id ASC
            LIMIT " . max(1, (int)$limit)
        );
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['match_type'] = 'close';
        }
        return $rows;
    }
}

/**
 * Procedural helper to get recommendations
 */
function getAIDessertRecommendations(PDO $pdo, string $mood, string $taste, int $limit = 3): array {
    $engine = new DessertRecommender($pdo);
    return $engine->getRecommendations($mood, $taste, $limit);
}

/**
 * Procedural helper to get the complete ranked list of related recommendations
 */
function getAllAIDessertRecommendations(PDO $pdo, string $mood, string $taste): array {
    $engine = new DessertRecommender($pdo);
    return $engine->getAllRecommendations($mood, $taste);
}
