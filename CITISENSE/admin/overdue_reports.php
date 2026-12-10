<?php
/*
 * CitiSense admin — run the automatic Overdue check now (POST, admin only).
 *
 * The rules and the work are in partial/overdue.php. The same check also
 * runs on every admin page load and from the scheduled job
 * cron/check_overdue.php, so calling this endpoint is optional.
 */
session_start();

header("Content-Type: application/json; charset=UTF-8");

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function overdueResponse(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    overdueResponse(405, ["success" => false, "message" => "Method not allowed."]);
}

$adminID = trim((string) ($_SESSION["admin_id"] ?? ""));
$barangayID = trim((string) ($_SESSION["barangay_id"] ?? ""));

if ($adminID === "" || $barangayID === "") {
    overdueResponse(401, ["success" => false, "message" => "Your session has expired. Please log in again."]);
}

try {
    require_once __DIR__ . "/../config/database.php";
    require_once __DIR__ . "/partial/overdue.php";

    $stmt = $conn->prepare(
        "SELECT userID FROM users WHERE userID = ? AND barangayID = ? AND LOWER(role) = 'admin' LIMIT 1"
    );
    $stmt->bind_param("ss", $adminID, $barangayID);
    $stmt->execute();
    $isAdmin = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$isAdmin) {
        overdueResponse(403, ["success" => false, "message" => "Administrator access denied."]);
    }

    $updated = csRunOverdueCheck($conn, $barangayID, $adminID);

    overdueResponse(200, [
        "success" => true,
        "message" => "Overdue report check completed successfully.",
        "checkedAt" => csDbNow(),
        "updatedCount" => count($updated),
        "updatedReportIDs" => $updated,
    ]);
} catch (Throwable $error) {
    error_log("Automatic overdue check failed: " . $error->getMessage());
    overdueResponse(500, ["success" => false, "message" => "Unable to complete the overdue check. Check the PHP error log."]);
}
