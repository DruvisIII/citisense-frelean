<?php
/*
 * CitiSense API — community leaderboard of the resident's barangay.
 *
 * GET get_leaderboard.php?userID=USR001     (header X-Auth-Token)
 * {
 *   "success": true,
 *   "data": {
 *     "barangayName": "...",
 *     "pointValues": { "original": 10, "duplicate": 3 },
 *     "me": { "rank": 2, "points": 13, "reports": 2 },      rank null = no points yet
 *     "leaders": [ { "rank", "userID", "firstName", "lastName", "profilePic",
 *                    "points", "reports", "isMe" }, ... ]   best first, at most 50
 *     "myHistory": [ { "reportID", "categoryName", "change", "pointsAfter",
 *                      "label", "reason", "date" }, ... ]  newest first
 *     "rewards": {                                          the resident's own
 *       "balance": { "earned", "spent", "available" },
 *       "rewards": [ { "rewardID", "name", "description", "imagePath",
 *                      "pointsRequired", "quantity", "available",
 *                      "oncePerUser", "claimedByMe", "status", "pointsShort" } ],
 *       "claims":  [ { "redemptionID", "rewardID", "rewardName",
 *                      "pointsSpent", "date" } ]           newest first
 *     }
 *   }
 * }
 *
 * Points are not changed here: they are worked out by the admin site when
 * the barangay reviews reports. Ranking: csPointsLeaderboard() in rewards_core.php, the
 * same function the admin site's Leaderboard page uses, so both show the
 * same order. The barangay is the resident's own (from the users table).
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store");

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    exit;
}

require_once __DIR__ . "/config.php";

$userID = trim((string) ($_GET["userID"] ?? ""));
if ($userID === "") {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "User ID is required."]);
    exit;
}

require_once __DIR__ . "/auth.php";
citisense_require_user($conn, $userID);

require_once __DIR__ . "/rewards_core.php";
require_once __DIR__ . "/time_helpers.php"; // citisense_iso_time()

const LEADERBOARD_SIZE = 50;

try {
    $stmt = $conn->prepare(
        "SELECT u.barangayID, b.barangayName
         FROM users u LEFT JOIN barangay b ON b.barangayID = u.barangayID
         WHERE u.userID = ? LIMIT 1"
    );
    $stmt->bind_param("s", $userID);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $barangayID = (string) ($user["barangayID"] ?? "");
    $rows = $barangayID === "" ? [] : csPointsLeaderboard($conn, $barangayID);

    $me = ["rank" => null, "points" => 0, "reports" => 0];
    $leaders = [];
    foreach ($rows as $index => $row) {
        $isMe = (string) $row["userID"] === $userID;
        if ($isMe) {
            $me = ["rank" => $row["rank"], "points" => $row["points"], "reports" => $row["reports"]];
        }
        if ($index < LEADERBOARD_SIZE) {
            $leaders[] = [
                "rank" => $row["rank"],
                "userID" => (string) $row["userID"],
                "firstName" => (string) $row["firstName"],
                "lastName" => (string) $row["lastName"],
                "profilePic" => (string) ($row["profilePic"] ?? ""),
                "points" => $row["points"],
                "reports" => $row["reports"],
                "isMe" => $isMe,
            ];
        }
    }

    // Catch up on "you now have enough points" notifications for this
    // resident (normally sent when the barangay reviews reports).
    csSyncRewardEligibility($conn, $barangayID, [$userID]);
    $rewards = csRewardsForUser($conn, $userID, $barangayID);
    $rewards["claims"] = array_map(static function (array $claim) use ($conn): array {
        $claim["date"] = citisense_iso_time($conn, $claim["date"]);
        return $claim;
    }, $rewards["claims"]);

    echo json_encode([
        "success" => true,
        "message" => "Leaderboard retrieved successfully.",
        "data" => [
            "barangayName" => (string) ($user["barangayName"] ?? ""),
            "pointValues" => csPointValues(),
            "me" => $me,
            "leaders" => $leaders,
            // Private: only the logged-in resident's own history. $userID is
            // the user whose session token was checked above
            // (citisense_require_user), never another resident's.
            "myHistory" => array_map(static function (array $entry) use ($conn): array {
                $entry["date"] = citisense_iso_time($conn, $entry["date"]);
                return $entry;
            }, csUserPointsHistory($conn, $userID)),
            // Rewards of the resident's barangay and what they can redeem
            // (claims go through redeem_reward.php).
            "rewards" => $rewards,
        ],
    ]);
} catch (Throwable $error) {
    error_log("get_leaderboard failed: " . $error->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Failed to load the leaderboard."]);
}
