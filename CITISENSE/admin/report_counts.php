<?php
/*
 * CitiSense admin — current report counts as JSON (GET).
 *
 * Runs the automatic Overdue check first, then returns the same counts as
 * the Dashboard, the Reports tabs and the menu badge
 * (partial/report_counts.php). js/report-live.js asks for this every
 * minute, so the numbers and the Overdue tab stay right without reloading.
 *
 * Also returns the new announcement comments (partial/announcement_comments.php):
 *   counts.comments      all new comments (the Announcements menu badge)
 *   comments.unread      [announceID => new comments] (the "N new" badges)
 *   comments.latest      [announceID => newest comment ID] (open lists fetch what they lack)
 *   comments.count       [announceID => number of comments] (lists notice deleted comments)
 *
 * And the other menu badges: counts.messages (residents with unread
 * messages), counts.feedback (new feedback) and counts.possibleDuplicates
 * (groups to review), plus counts.residents / counts.banned (Residents
 * page) and counts.rewardClaims (Rewards page). The Reports and Possible Duplicates numbers change
 * only when the administrator acts on a report, not by viewing the page.
 */
session_start();

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store");

if (empty($_SESSION["admin_id"]) || empty($_SESSION["barangay_id"])) {
    http_response_code(401);
    echo json_encode(["success" => false, "message" => "Your session has ended. Please log in again."]);
    exit;
}

// Do not keep the session locked while the database is queried.
$adminID = (string) $_SESSION["admin_id"];
$barangayID = (string) $_SESSION["barangay_id"];
session_write_close();

try {
    require_once __DIR__ . "/../config/database.php";
    require_once __DIR__ . "/partial/overdue.php";
    require_once __DIR__ . "/partial/report_counts.php";
    require_once __DIR__ . "/partial/announcement_comments.php";

    $changed = csAutoOverdueCheck($conn, $barangayID, $adminID);

    $counts = csReportCounts($conn, $barangayID);
    $comments = annUnreadCommentCounts($conn, $barangayID);
    $counts["comments"] = $comments["total"];

    // The other menu badges (same functions as partial/sidebar.php).
    require_once __DIR__ . "/partial/duplicates.php";
    require_once __DIR__ . "/partial/messages.php";
    require_once __DIR__ . "/partial/resident_messages.php";
    require_once __DIR__ . "/partial/feedback.php";
    $counts["messages"] = csUnreadResidentCount($conn, $barangayID);
    $counts["feedback"] = csUnreadFeedbackCount($conn, $barangayID);
    // Rewards page: number of claims made in the app (partial/rewards_core.php).
    require_once __DIR__ . "/partial/rewards_core.php";
    $counts["rewardClaims"] = csRewardClaimCount($conn, $barangayID);
    // Residents page: "N active residents" and the Residents / Banned Users tabs.
    require_once __DIR__ . "/partial/bans.php";
    try {
        $counts += csResidentCounts($conn, $barangayID);
    } catch (Throwable $residentError) {
        error_log("CitiSense resident counts failed: " . $residentError->getMessage());
    }
    try {
        $counts["possibleDuplicates"] = count(csGroupDuplicatePairs(csFindDuplicatePairs($conn, $barangayID, false)));
    } catch (Throwable $duplicateError) {
        error_log("CitiSense possible duplicates count failed: " . $duplicateError->getMessage());
    }

    echo json_encode([
        "success" => true,
        "counts" => $counts,
        "becameOverdue" => $changed,
        "comments" => [
            "unread" => (object) $comments["byAnnouncement"],
            "latest" => (object) $comments["latest"],
            "count" => (object) $comments["count"],
        ],
    ]);
} catch (Throwable $error) {
    error_log("CitiSense report counts failed: " . $error->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "The counts could not be loaded."]);
}
