<?php
/*
 * CitiSense admin — ban or unban a resident (Residents page).
 *
 * POST JSON:
 *   { "action": "ban",   "userID": "USR001", "reason": "optional text" }
 *   { "action": "unban", "userID": "USR001" }
 *
 * Only an administrator, only residents of the administrator's own
 * barangay. Banning never deletes or changes the resident's account,
 * reports, messages or comments: it adds a row to user_bans
 * (partial/bans.php); unbanning fills in liftedAt / liftedBy.
 */

session_start();

header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store");

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function banResponse(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Allow: POST");
    banResponse(405, ["success" => false, "message" => "Invalid request method."]);
}

// JSON only: a form on another website cannot send this without the browser's permission check.
if (stripos((string) ($_SERVER["CONTENT_TYPE"] ?? ""), "application/json") !== 0) {
    banResponse(415, ["success" => false, "message" => "Invalid request."]);
}

$adminID = trim((string) ($_SESSION["admin_id"] ?? ""));
$barangayID = trim((string) ($_SESSION["barangay_id"] ?? ""));

if ($adminID === "" || $barangayID === "") {
    banResponse(401, ["success" => false, "message" => "Your session has expired. Please log in again."]);
}

$input = json_decode((string) file_get_contents("php://input"), true);
$action = (string) ($input["action"] ?? "");
$userID = trim((string) ($input["userID"] ?? ""));
$reason = trim((string) ($input["reason"] ?? ""));

if (!in_array($action, ["ban", "unban"], true) || $userID === "" || strlen($userID) > 50) {
    banResponse(400, ["success" => false, "message" => "Invalid request data."]);
}
if (mb_strlen($reason) > 500) {
    banResponse(400, ["success" => false, "message" => "Please keep the reason under 500 characters."]);
}

try {
    require_once __DIR__ . "/../config/database.php";
    require_once __DIR__ . "/partial/schema.php";
    require_once __DIR__ . "/partial/bans.php";

    if (!csEnsureSchema($conn)) {
        banResponse(500, ["success" => false, "message" => "The database is not ready. Open Database Check for details."]);
    }

    // The person acting must still be an administrator of this barangay.
    $stmt = $conn->prepare("SELECT userID FROM users WHERE userID = ? AND barangayID = ? AND role = 'admin' LIMIT 1");
    $stmt->bind_param("ss", $adminID, $barangayID);
    $stmt->execute();
    $isAdmin = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$isAdmin) {
        banResponse(403, ["success" => false, "message" => "Administrator access denied."]);
    }

    // Only residents of this barangay can be banned (never an administrator).
    $stmt = $conn->prepare("SELECT userID, firstName, lastName FROM users WHERE userID = ? AND barangayID = ? AND role = 'resident' LIMIT 1");
    $stmt->bind_param("ss", $userID, $barangayID);
    $stmt->execute();
    $resident = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$resident) {
        banResponse(404, ["success" => false, "message" => "This resident could not be found in your barangay."]);
    }
    $name = trim($resident["firstName"] . " " . $resident["lastName"]) ?: "The resident";

    $conn->begin_transaction();
    $active = csActiveBan($conn, $userID);
    $now = csDbNow();

    if ($action === "ban") {
        if ($active) {
            $conn->rollback();
            banResponse(409, ["success" => false, "message" => $name . " is already banned."]);
        }
        $reasonValue = $reason !== "" ? $reason : null;
        $stmt = $conn->prepare(
            "INSERT INTO user_bans (userID, barangayID, reason, bannedBy, bannedAt) VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->bind_param("sssss", $userID, $barangayID, $reasonValue, $adminID, $now);
        $stmt->execute();
        $stmt->close();
        $conn->commit();

        banResponse(200, [
            "success" => true,
            "message" => $name . " was banned and moved to Banned Users. Their account and records are kept.",
        ]);
    }

    if (!$active) {
        $conn->rollback();
        banResponse(409, ["success" => false, "message" => $name . " is not banned."]);
    }
    $stmt = $conn->prepare(
        "UPDATE user_bans SET liftedBy = ?, liftedAt = ? WHERE banID = ? AND liftedAt IS NULL"
    );
    $banID = (int) $active["banID"];
    $stmt->bind_param("ssi", $adminID, $now, $banID);
    $stmt->execute();
    $stmt->close();
    $conn->commit();

    banResponse(200, [
        "success" => true,
        "message" => "The ban on " . $name . " was lifted. They are back in the Residents list and can use their account again.",
    ]);
} catch (Throwable $error) {
    if (isset($conn) && $conn instanceof mysqli) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }
    }
    error_log("CitiSense ban/unban failed: " . $error->getMessage());
    banResponse(500, ["success" => false, "message" => "The change could not be saved. Please try again."]);
}
