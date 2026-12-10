<?php
/*
 * CitiSense — scheduled Overdue check for ALL barangays.
 *
 * Marks reports Overdue when their expected completion date has passed
 * (rules: admin/partial/overdue.php), so statuses are correct in the admin
 * site AND in the mobile app even when no administrator is logged in.
 *
 * Run it in ONE of these ways (every 1–5 minutes is plenty):
 *
 *   1. Cron command (Linux cron, Railway "Cron Schedule", etc.):
 *        php cron/check_overdue.php
 *      e.g. crontab:  * /5 * * * *  cd /app && php cron/check_overdue.php   (no space in "* /5")
 *
 *   2. Always-running worker (a second service with this start command):
 *        php cron/check_overdue.php --loop=60
 *
 *   3. Web request (an external scheduler such as cron-job.org), only when
 *      the environment variable CS_CRON_TOKEN is set:
 *        https://<admin-site>/cron/check_overdue.php?token=<CS_CRON_TOKEN>
 *      (or header "X-Cron-Token: <CS_CRON_TOKEN>"). Without the variable the
 *      web route is switched off.
 *
 * Uses the same database settings as the admin site (DB_HOST, DB_USER, …).
 */

$isCli = PHP_SAPI === "cli";

if (!$isCli) {
    header("Content-Type: application/json; charset=UTF-8");
    header("Cache-Control: no-store");
    $expected = trim((string) getenv("CS_CRON_TOKEN"));
    $given = (string) ($_SERVER["HTTP_X_CRON_TOKEN"] ?? $_GET["token"] ?? "");
    if ($expected === "" || !hash_equals($expected, $given)) {
        http_response_code(404);
        echo json_encode(["success" => false]);
        exit;
    }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../admin/partial/overdue.php";

/** One pass over every barangay with due reports. */
function cronOverduePass(mysqli $conn): array
{
    $summary = [];
    foreach (csBarangaysWithDueReports($conn) as $barangayID) {
        try {
            $changed = csRunOverdueCheck($conn, $barangayID);
            if ($changed) {
                $summary[$barangayID] = $changed;
            }
        } catch (Throwable $error) {
            error_log("CitiSense scheduled overdue check failed for " . $barangayID . ": " . $error->getMessage());
            $summary[$barangayID] = "error";
        }
    }
    return $summary;
}

$loop = 0;
if ($isCli) {
    foreach (array_slice($argv, 1) as $arg) {
        if (preg_match('/^--loop=(\d+)$/', $arg, $m)) {
            $loop = max(15, (int) $m[1]);
        }
    }
}

do {
    try {
        $summary = cronOverduePass($conn);
        $line = "[" . date("Y-m-d H:i:s") . " " . CS_DISPLAY_TIMEZONE . "] overdue check: "
            . ($summary ? json_encode($summary) : "nothing due");
        if ($isCli) {
            echo $line, PHP_EOL;
        }
    } catch (Throwable $error) {
        error_log("CitiSense scheduled overdue check failed: " . $error->getMessage());
        if ($isCli) {
            fwrite(STDERR, "overdue check failed: " . $error->getMessage() . PHP_EOL);
            if (!$loop) {
                exit(1);
            }
        } else {
            http_response_code(500);
            echo json_encode(["success" => false]);
            exit;
        }
    }

    if ($loop) {
        sleep($loop);
        // Reconnect if the database closed an idle connection.
        try {
            $conn->query("SELECT 1");
        } catch (Throwable $error) {
            require __DIR__ . "/../config/database.php";
        }
    }
} while ($loop);

if (!$isCli) {
    echo json_encode(["success" => true, "updated" => $summary]);
}
