<?php
/*
 * CitiSense API — report categories, from the categories table.
 *
 * GET get_categories.php
 *   { "success": true, "data": [ { "categoryID": "CATE001", "categoryName": "Waste Accumulation" }, ... ] }
 *
 * The app shows its own list of category names (with icons) and uses this
 * list to send the right categoryID for each name. Missing categories
 * (Blocked Drainage, Flooding, ...) are added first (rewards_core.php).
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Accept");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(200);
    exit;
}

require_once __DIR__ . "/config.php";
require_once __DIR__ . "/rewards_core.php";

try {
    csEnsureRewardsSchema($conn);

    $categories = [];
    $result = $conn->query("SELECT categoryID, categoryName FROM categories ORDER BY categoryID ASC");
    while ($row = $result->fetch_assoc()) {
        $categories[] = [
            "categoryID" => (string) $row["categoryID"],
            "categoryName" => (string) $row["categoryName"],
        ];
    }

    echo json_encode(["success" => true, "data" => $categories]);
} catch (Throwable $error) {
    error_log("get_categories failed: " . $error->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Failed to retrieve categories."]);
}
