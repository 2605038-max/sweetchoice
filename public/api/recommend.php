<?php
/**
 * Sweet Choice - AI Recommendation API Endpoint
 * Returns JSON recommended desserts based on feeling (mood) and flavor (taste) tag slugs.
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/language.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/pairings.php';
require_once __DIR__ . '/../../includes/recommendation.php';

$pdo = getDB();

$mood = trim($_GET['mood'] ?? 'happy');
$taste = trim($_GET['taste'] ?? 'cake');
// scope=all returns the complete ranked list of related products (Show All Recommendations)
$scope = (($_GET['scope'] ?? '') === 'all') ? 'all' : 'top';

try {
    $allRecommendations = getAllAIDessertRecommendations($pdo, $mood, $taste);
    $recommendations = ($scope === 'all')
        ? $allRecommendations
        : getAIDessertRecommendations($pdo, $mood, $taste, 3);
    $output = [];
    $seenIds = [];
    // Close-match notice applies only when no product matched both tags (exact matches always rank first)
    $isCloseMatch = !empty($recommendations) && (($recommendations[0]['match_type'] ?? 'exact') !== 'exact');

    foreach ($recommendations as $item) {
        $itemId = (int)$item['id'];
        if (isset($seenIds[$itemId])) {
            continue;
        }
        $seenIds[$itemId] = true;
        $matchType = $item['match_type'] ?? 'exact';
        $pricing = getProductPricing($item);
        $output[] = [
            'id' => $itemId,
            'name' => getLocalized($item, 'name'),
            'category_name' => getLocalized($item, 'category_name'),
            'description' => getLocalized($item, 'description'),
            'price' => $pricing['current_price'],
            'original_price' => $pricing['original_price'],
            'is_on_sale' => $pricing['is_on_sale'],
            'sale_discount_percent' => $pricing['sale_discount_percent'],
            'image' => $item['image'],
            'availability' => $item['availability'],
            'stock' => (int)$item['stock'],
            'match_type' => $matchType
        ];
    }

    echo json_encode([
        'success' => true,
        'mood' => $mood,
        'taste' => $taste,
        'scope' => $scope,
        'is_close_match' => $isCloseMatch,
        'total_count' => count($allRecommendations),
        'recommendations' => $output
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Recommendation engine encountered an issue.'
    ]);
}
