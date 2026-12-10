<?php
session_start();

header("Content-Type: application/json; charset=UTF-8");

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/*
|--------------------------------------------------------------------------
| JSON RESPONSE
|--------------------------------------------------------------------------
*/
function statusJsonResponse(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/*
|--------------------------------------------------------------------------
| LOAD REPORTING CYCLES
|--------------------------------------------------------------------------
| Must match the cycle-classification rules in reportView.php:
| - Rejected reports are left out of cycles entirely.
| - Reports are grouped by barangay, category, and location.
| - The earliest report in a cycle is the Original.
| - Later reports are duplicates while that Original is open.
| - A report submitted after a resolved Original's recorded resolution
|   timestamp starts a new cycle.
| - If resolution history is missing, use the Original's submission time
|   only as the same grouping fallback used by reportView.php.
|--------------------------------------------------------------------------
*/
function statusLoadCycles(
    mysqli $conn,
    string $barangayID,
    string $categoryID,
    string $locationID
): array {
    $stmt = $conn->prepare(
        "SELECT
            reportID,
            userID,
            statusID,
            dateReported
         FROM reports
         WHERE barangayID = ?
           AND categoryID = ?
           AND locationID = ?
           AND statusID NOT IN (
               SELECT rs.statusID FROM stats rs
               WHERE LOWER(TRIM(rs.statusName)) = 'rejected'
           )
         ORDER BY dateReported ASC, reportID ASC
         FOR UPDATE"
    );

    $stmt->bind_param(
        "sss",
        $barangayID,
        $categoryID,
        $locationID
    );

    $stmt->execute();
    $reports = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (!$reports) {
        return [];
    }

    $historyStmt = $conn->prepare(
        "SELECT MIN(dateChanged) AS resolvedAt
         FROM reporthistory
         WHERE reportID = ?
           AND statusID = 'STAT003'"
    );

    $cycles = [];
    $currentCycle = null;
    $currentResolvedAt = null;

    foreach ($reports as $report) {
        $startNewCycle = ($currentCycle === null);

        if ($currentCycle !== null) {
            $currentOriginal = $currentCycle["reports"][0];

            if ((string) $currentOriginal["statusID"] === "STAT003") {
                $cycleBoundary = $currentResolvedAt;

                if ($cycleBoundary === null || $cycleBoundary === "") {
                    $cycleBoundary =
                        (string) $currentOriginal["dateReported"];
                }

                if (
                    strcmp(
                        (string) $report["dateReported"],
                        (string) $cycleBoundary
                    ) > 0
                ) {
                    $startNewCycle = true;
                }
            }
        }

        if ($startNewCycle) {
            if ($currentCycle !== null) {
                $cycles[] = $currentCycle;
            }

            $currentCycle = [
                "originalID" => (string) $report["reportID"],
                "reports" => []
            ];

            $originalID = (string) $report["reportID"];

            $historyStmt->bind_param("s", $originalID);
            $historyStmt->execute();

            $history = $historyStmt->get_result()->fetch_assoc();
            $currentResolvedAt = $history["resolvedAt"] ?? null;
        }

        $currentCycle["reports"][] = $report;
    }

    if ($currentCycle !== null) {
        $cycles[] = $currentCycle;
    }

    $historyStmt->close();

    return $cycles;
}

/*
|--------------------------------------------------------------------------
| FIND A CYCLE BY ITS ORIGINAL REPORT ID
|--------------------------------------------------------------------------
*/
function statusFindOriginalCycle(
    array $cycles,
    string $reportID
): ?array {
    foreach ($cycles as $cycle) {
        if ((string) $cycle["originalID"] === $reportID) {
            return $cycle;
        }
    }

    return null;
}

/*
|--------------------------------------------------------------------------
| RECORD STATUS HISTORY AND NOTIFY THE RESIDENT
|--------------------------------------------------------------------------
*/
function statusRecordChange(
    mysqli $conn,
    string $reportID,
    string $residentID,
    string $adminID,
    string $statusID,
    string $statusName,
    ?string $remarks
): void {
    $historyID = "H" . bin2hex(random_bytes(16));
    $dateChanged = csDbNow();

    $stmt = $conn->prepare(
        "INSERT INTO reporthistory
            (historyID, reportID, userID, statusID, remarks, dateChanged)
         VALUES (?, ?, ?, ?, ?, ?)"
    );

    $stmt->bind_param(
        "ssssss",
        $historyID,
        $reportID,
        $adminID,
        $statusID,
        $remarks,
        $dateChanged
    );

    $stmt->execute();
    $stmt->close();

    $notifID = "N" . bin2hex(random_bytes(16));

    $statusKey = strtolower(trim($statusName));

    if ($statusKey === "rejected") {
        $message = "Your report " . $reportID . " was not accepted."
            . ($remarks !== null && $remarks !== "" ? " Reason: " . $remarks : "");
    } elseif ($statusKey === "pending") {
        $message = "Your report " . $reportID . " is back to Pending and will be reviewed again.";
    } else {
        $message = "Your report " . $reportID . " is now " . $statusName . ".";

        if ($remarks !== null && $remarks !== "") {
            $message .= " The administrator also left a remark.";
        }
    }

    $stmt = $conn->prepare(
        "INSERT INTO notification
            (notifID, userID, reportID, message, isRead)
         VALUES (?, ?, ?, ?, 0)"
    );

    $stmt->bind_param(
        "ssss",
        $notifID,
        $residentID,
        $reportID,
        $message
    );

    $stmt->execute();
    $stmt->close();
}

/*
|--------------------------------------------------------------------------
| REQUEST METHOD
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Allow: POST");

    statusJsonResponse(405, [
        "success" => false,
        "message" => "Invalid request method."
    ]);
}

/*
|--------------------------------------------------------------------------
| ADMIN SESSION
|--------------------------------------------------------------------------
*/
$adminID = trim((string) ($_SESSION["admin_id"] ?? ""));
$barangayID = trim((string) ($_SESSION["barangay_id"] ?? ""));

if ($adminID === "" || $barangayID === "") {
    statusJsonResponse(401, [
        "success" => false,
        "message" => "Your session has expired. Please log in again."
    ]);
}

/*
|--------------------------------------------------------------------------
| DATABASE CONNECTION AND STATUS UPDATE
|--------------------------------------------------------------------------
*/
$transactionStarted = false;

try {
    require_once __DIR__ . "/../config/database.php";

    if (!isset($conn) || !($conn instanceof mysqli)) {
        throw new RuntimeException("Database connection unavailable.");
    }

    /*
    |--------------------------------------------------------------------------
    | READ JSON REQUEST
    |--------------------------------------------------------------------------
    */
    $input = json_decode(file_get_contents("php://input"), true);

    if (!is_array($input)) {
        statusJsonResponse(400, [
            "success" => false,
            "message" => "Invalid request data. Expected JSON."
        ]);
    }

    $reportID = trim((string) ($input["reportID"] ?? ""));
    $statusID = trim((string) ($input["statusID"] ?? ""));
    $remarks = trim((string) ($input["remarks"] ?? ""));

    /* Back to New (Pending) restores the original status: no message is kept. */
    if ($statusID === "STAT001") {
        $remarks = "";
    }

    /* "rejected" (or the Rejected status ID) is accepted as a target. */
    require_once __DIR__ . "/partial/schema.php";
    require_once __DIR__ . "/partial/duplicate_links.php";
    require_once __DIR__ . "/partial/points.php";
    csEnsureSchema($conn);
    $rejectedStatusID = csRejectedStatusID($conn);

    if (strtolower($statusID) === "rejected") {
        $statusID = $rejectedStatusID;
    }

    if (
        $reportID === "" ||
        strlen($reportID) > 50 ||
        !in_array($statusID, ["STAT001", "STAT002", "STAT003", $rejectedStatusID], true) ||
        strlen($remarks) > 10000
    ) {
        statusJsonResponse(400, [
            "success" => false,
            "message" => "Invalid report ID, status, or remarks."
        ]);
    }

    if ($statusID === $rejectedStatusID && mb_strlen($remarks) < 5) {
        statusJsonResponse(400, [
            "success" => false,
            "message" => "Please write a short reason so the resident knows why the report was rejected."
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | VERIFY THAT THE SESSION BELONGS TO AN ADMIN IN THIS BARANGAY
    |--------------------------------------------------------------------------
    */
    $stmt = $conn->prepare(
        "SELECT userID
         FROM users
         WHERE userID = ?
           AND barangayID = ?
           AND LOWER(role) = 'admin'
         LIMIT 1"
    );

    $stmt->bind_param("ss", $adminID, $barangayID);
    $stmt->execute();

    $authorized = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$authorized) {
        statusJsonResponse(403, [
            "success" => false,
            "message" => "Administrator access denied."
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | BEGIN TRANSACTION
    |--------------------------------------------------------------------------
    */
    $conn->begin_transaction();
    $transactionStarted = true;

    /*
    |--------------------------------------------------------------------------
    | FIND THE SELECTED REPORT
    |--------------------------------------------------------------------------
    */
    $stmt = $conn->prepare(
        "SELECT reportID, userID, categoryID, locationID, statusID
         FROM reports
         WHERE reportID = ?
           AND barangayID = ?
         LIMIT 1"
    );

    $stmt->bind_param("ss", $reportID, $barangayID);
    $stmt->execute();

    $reportKey = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$reportKey) {
        throw new RuntimeException(
            "Report not found in your barangay."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | A REPORT LINKED AS A DUPLICATE FOLLOWS ITS MAIN REPORT
    |--------------------------------------------------------------------------
    */
    $linkedMainID = csLinkedMainOf($conn, $reportID);

    if ($linkedMainID !== "") {
        $conn->rollback();
        $transactionStarted = false;

        statusJsonResponse(409, [
            "success" => false,
            "message" => "Report " . $reportID . " is a duplicate of report " . $linkedMainID
                . " and always has the same status. Change report " . $linkedMainID . " instead."
        ]);
    }

    $categoryID = (string) $reportKey["categoryID"];
    $locationID = (string) $reportKey["locationID"];

    /*
    |--------------------------------------------------------------------------
    | FIND THE TARGET STATUS NAME FROM THE DATABASE
    |--------------------------------------------------------------------------
    */
    $stmt = $conn->prepare(
        "SELECT statusName
         FROM stats
         WHERE statusID = ?
         LIMIT 1"
    );

    $stmt->bind_param("s", $statusID);
    $stmt->execute();

    $target = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$target) {
        throw new RuntimeException(
            "The selected status does not exist."
        );
    }

    $targetStatusName = (string) $target["statusName"];

    /*
    |--------------------------------------------------------------------------
    | RESTORE A REJECTED REPORT
    |--------------------------------------------------------------------------
    | Rejected reports are left out of the Original/Duplicate cycles, so they
    | are restored one at a time. Back to Pending is the only way out.
    */
    if ((string) $reportKey["statusID"] === $rejectedStatusID) {
        if ($statusID !== "STAT001") {
            throw new RuntimeException(
                "A rejected report can only be restored to Pending."
            );
        }

        $updateStmt = $conn->prepare(
            "UPDATE reports SET statusID = 'STAT001' WHERE reportID = ? AND barangayID = ?"
        );
        $updateStmt->bind_param("ss", $reportID, $barangayID);
        $updateStmt->execute();
        $updateStmt->close();

        statusRecordChange(
            $conn,
            $reportID,
            (string) $reportKey["userID"],
            $adminID,
            "STAT001",
            $targetStatusName,
            $remarks === "" ? null : $remarks
        );

        // Its linked duplicates follow it back to Pending.
        $linkedUpdated = csSyncLinkedDuplicates($conn, $barangayID, $reportID, $adminID);

        $conn->commit();
        csRecalculatePoints($conn, $barangayID, $adminID); // community points (partial/points.php)
        $transactionStarted = false;

        statusJsonResponse(200, [
            "success" => true,
            "changed" => true,
            "message" => "Report " . $reportID . " was restored to Pending."
                . ($linkedUpdated ? " " . count($linkedUpdated) . " linked duplicate report(s) follow it." : ""),
            "reportID" => $reportID,
            "statusID" => "STAT001",
            "statusName" => $targetStatusName,
            "updatedReportIDs" => [$reportID]
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | LOAD CYCLES AND CONFIRM THE SELECTED REPORT IS THE ORIGINAL
    |--------------------------------------------------------------------------
    */
    $cycles = statusLoadCycles(
        $conn,
        $barangayID,
        $categoryID,
        $locationID
    );

    $cycle = statusFindOriginalCycle($cycles, $reportID);

    if ($cycle === null || empty($cycle["reports"])) {
        throw new RuntimeException(
            "Only the Original Report can be updated. Duplicate Reports follow their Original Report."
        );
    }

    /*
     * The cycle is ordered by dateReported and reportID.
     * Its first report is the Original.
     */
    $originalReport = $cycle["reports"][0];

    if ((string) $originalReport["reportID"] !== $reportID) {
        throw new RuntimeException(
            "Only the Original Report can be updated. Duplicate Reports follow their Original Report."
        );
    }

    $currentStatusID = (string) $originalReport["statusID"];

    /*
    |--------------------------------------------------------------------------
    | ALLOWED STATUS TRANSITIONS
    |--------------------------------------------------------------------------
    */
    /*
     * An accepted report (In Progress or Overdue) can still be changed:
     * resolved, rejected, or moved back to Pending. Resolved is final.
     * Moving Overdue back to In Progress is done by setting a new
     * expected completion date (update_report_timeline.php).
     */
    $allowedTransitions = [
        "STAT001" => ["STAT002", "STAT003", $rejectedStatusID],
        "STAT002" => ["STAT001", "STAT003", $rejectedStatusID],
        "STAT003" => [],
        "STAT004" => ["STAT001", "STAT003", $rejectedStatusID]
    ];

    if ($currentStatusID === "STAT003") {
        if ($statusID !== "STAT003") {
            throw new RuntimeException(
                "This reporting cycle is already resolved and closed."
            );
        }

        $conn->commit();
        csRecalculatePoints($conn, $barangayID, $adminID); // community points (partial/points.php)
        $transactionStarted = false;

        statusJsonResponse(200, [
            "success" => true,
            "changed" => false,
            "message" => "This reporting cycle is already resolved.",
            "updatedReportIDs" => []
        ]);
    }

    if (
        $currentStatusID !== $statusID &&
        !in_array(
            $statusID,
            $allowedTransitions[$currentStatusID] ?? [],
            true
        )
    ) {
        throw new RuntimeException(
            "This status transition is not allowed."
        );
    }

    if ($currentStatusID === $statusID) {
        $conn->commit();
        csRecalculatePoints($conn, $barangayID, $adminID); // community points (partial/points.php)
        $transactionStarted = false;

        statusJsonResponse(200, [
            "success" => true,
            "changed" => false,
            "message" => "The Original Report already has this status.",
            "updatedReportIDs" => []
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE THE ORIGINAL AND ITS DUPLICATES
    |--------------------------------------------------------------------------
    | Record history and create a notification for each report whose status
    | changes. Any failure rolls back all changes in this transaction.
    |--------------------------------------------------------------------------
    */
    $updatedReportIDs = [];
    $remarksValue = $remarks === "" ? null : $remarks;

    $updateStmt = $conn->prepare(
        "UPDATE reports
         SET statusID = ?
         WHERE reportID = ?
           AND barangayID = ?"
    );

    foreach ($cycle["reports"] as $report) {
        $affectedReportID = (string) $report["reportID"];
        $residentID = (string) $report["userID"];
        $oldStatusID = (string) $report["statusID"];

        if ($oldStatusID === $statusID) {
            continue;
        }

        $updateStmt->bind_param(
            "sss",
            $statusID,
            $affectedReportID,
            $barangayID
        );

        $updateStmt->execute();

        if ($updateStmt->affected_rows !== 1) {
            throw new RuntimeException(
                "A report could not be updated. No changes were saved."
            );
        }

        statusRecordChange(
            $conn,
            $affectedReportID,
            $residentID,
            $adminID,
            $statusID,
            $targetStatusName,
            $remarksValue
        );

        $updatedReportIDs[] = $affectedReportID;
    }

    $updateStmt->close();

    /*
    |--------------------------------------------------------------------------
    | LINKED DUPLICATES TAKE THE SAME STATUS (same transaction)
    |--------------------------------------------------------------------------
    */
    foreach ($updatedReportIDs as $changedID) {
        foreach (csSyncLinkedDuplicates($conn, $barangayID, $changedID, $adminID) as $linkedID) {
            $updatedReportIDs[] = $linkedID;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | COMMIT SUCCESSFUL CHANGES
    |--------------------------------------------------------------------------
    */
    $conn->commit();
    csRecalculatePoints($conn, $barangayID, $adminID); // community points (partial/points.php)
    $transactionStarted = false;

    statusJsonResponse(200, [
        "success" => true,
        "changed" => count($updatedReportIDs) > 0,
        "message" => "Report " . $reportID
            . (count($updatedReportIDs) > 1 ? " and " . (count($updatedReportIDs) - 1) . " similar report(s)" : "")
            . " " . (count($updatedReportIDs) > 1 ? "are" : "is") . " now " . $targetStatusName . ".",
        "reportID" => $reportID,
        "statusID" => $statusID,
        "statusName" => $targetStatusName,
        "updatedReportIDs" => $updatedReportIDs
    ]);

} catch (Throwable $error) {
    if (
        $transactionStarted &&
        isset($conn) &&
        $conn instanceof mysqli
    ) {
        try {
            $conn->rollback();
        } catch (Throwable $rollbackError) {
            error_log(
                "Status rollback failed: " .
                $rollbackError->getMessage()
            );
        }
    }

    error_log(
        "Report status update failed: " . $error->getMessage()
    );

    $clientErrors = [
        "Report not found in your barangay.",
        "The selected status does not exist.",
        "This reporting cycle is already resolved and closed.",
        "Only the Original Report can be updated. Duplicate Reports follow their Original Report.",
        "This status transition is not allowed.",
        "A report could not be updated. No changes were saved."
    ];

    $isClientError = in_array(
        $error->getMessage(),
        $clientErrors,
        true
    );

    statusJsonResponse($isClientError ? 409 : 500, [
        "success" => false,
        "message" => $isClientError
            ? $error->getMessage()
            : "Unable to update report status. Check the PHP error log for details."
    ]);
}

