<?php
/*
 * CitiSense API — claim a reward with points.
 *
 * POST redeem_reward.php   (header X-Auth-Token)
 *   userID    the logged-in resident (must match the session token)
 *   rewardID  the reward to claim
 *
 * {
 *   "success": true,
 *   "code": "redeemed",
 *   "message": "You redeemed Umbrella for 150 points.",
 *   "data": { "redemptionID", "rewardName", "pointsSpent",
 *             "balance": { "earned", "spent", "available" } }
 * }
 * When the reward cannot be claimed, "success" is false and "code" says
 * why (out_of_stock, already_claimed, not_enough_points, inactive,
 * not_found, not_allowed, error); nothing was spent.
 *
 * Every check (session, points, stock, once per resident) is done again
 * on the server inside one database transaction: csRedeemReward() in
 * rewards_core.php. The app's own checks only decide how the button looks.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store");

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    exit;
}

require_once __DIR__ . "/config.php";

$userID = trim((string) ($_POST["userID"] ?? ""));
$rewardID = (int) ($_POST["rewardID"] ?? 0);

if ($userID === "" || $rewardID <= 0) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Please choose a reward."]);
    exit;
}

require_once __DIR__ . "/auth.php";
citisense_require_user($conn, $userID); // the token must belong to $userID (and not be banned)

require_once __DIR__ . "/rewards_core.php";

$result = csRedeemReward($conn, $userID, $rewardID);

$response = [
    "success" => $result["success"],
    "code" => $result["code"],
    "message" => $result["message"],
];
if ($result["success"]) {
    $response["data"] = [
        "redemptionID" => $result["redemptionID"],
        "rewardName" => $result["rewardName"],
        "pointsSpent" => $result["pointsSpent"],
        "balance" => $result["balance"],
    ];
}

if ($result["code"] === "error") {
    http_response_code(500);
} elseif (!$result["success"]) {
    http_response_code(409); // could not be claimed now; nothing changed
}
echo json_encode($response);
