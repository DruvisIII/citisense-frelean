<?php
/*
 * CitiSense admin — automatic Overdue check.
 *
 * A report becomes Overdue when ALL of these are true:
 *   - it is In Progress (accepted, not resolved/rejected),
 *   - it has a real expected completion date (the mobile app fills
 *     "timeline" with the submission time; that placeholder is ignored),
 *   - that date and time has passed (compared with the database clock,
 *     both in the storage timezone, see config/timezone.php),
 *   - it is not a confirmed duplicate: a confirmed duplicate always follows
 *     its main report (partial/duplicate_links.php) and is never checked on
 *     its own.
 * Repeat reports at the same place (partial/report_cycles.php) become
 * Overdue together with their first report, as before, and confirmed
 * duplicates follow their main report.
 *
 * Resolved and Rejected reports are never touched. A report whose date is
 * moved into the future before it passes simply is not picked; an Overdue
 * report that gets a new date goes back to In Progress
 * (update_report_timeline.php).
 *
 * The check runs:
 *   - on every admin page load (csAutoOverdueCheck(), one quick query when
 *     nothing is due),
 *   - from the scheduled job cron/check_overdue.php (every few minutes),
 *     so statuses are right in the mobile app even when no administrator is
 *     using the admin site,
 *   - from admin/overdue_reports.php (manual / old callers).
 */

require_once __DIR__ . "/report_cycles.php";
require_once __DIR__ . "/duplicate_links.php";

if (!function_exists("csRunOverdueCheck")) {

    /** SQL condition: In Progress with a real expected completion date that has passed. */
    function csOverdueDueSQL(string $alias = "r"): string
    {
        return "$alias.statusID = 'STAT002'
            AND $alias.timeline IS NOT NULL
            AND $alias.timeline <> $alias.dateReported
            AND $alias.timeline <= NOW()";
    }

    /** IDs of reports in this barangay whose deadline has passed (one indexed query). */
    function csOverdueCandidates(mysqli $conn, string $barangayID): array
    {
        $stmt = $conn->prepare(
            "SELECT r.reportID FROM reports r WHERE r.barangayID = ? AND " . csOverdueDueSQL("r")
        );
        $stmt->bind_param("s", $barangayID);
        $stmt->execute();
        $ids = array_map("strval", array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), "reportID"));
        $stmt->close();
        return $ids;
    }

    /** Who the history entry is recorded for: the given admin, else the barangay's first admin. */
    function csOverdueActor(mysqli $conn, string $barangayID, string $actorID): string
    {
        if ($actorID !== "") {
            return $actorID;
        }
        $stmt = $conn->prepare(
            "SELECT userID FROM users WHERE barangayID = ? AND LOWER(role) = 'admin' ORDER BY userID LIMIT 1"
        );
        $stmt->bind_param("s", $barangayID);
        $stmt->execute();
        $id = (string) ($stmt->get_result()->fetch_assoc()["userID"] ?? "");
        $stmt->close();
        return $id;
    }

    /**
     * Mark every due report of the barangay Overdue (with its repeat reports and
     * confirmed duplicates), with a history entry and a notification for each
     * resident. Returns the IDs of reports that changed.
     */
    function csRunOverdueCheck(mysqli $conn, string $barangayID, string $actorID = ""): array
    {
        $candidates = csOverdueCandidates($conn, $barangayID);
        if (!$candidates) {
            return [];
        }

        $links = csDuplicateLinkMap($conn, $barangayID);
        $cycles = csClassifyReportCycles($conn, $barangayID);
        $actor = csOverdueActor($conn, $barangayID, $actorID);

        $changed = [];
        $conn->begin_transaction();

        try {
            $lock = $conn->prepare(
                "SELECT r.reportID FROM reports r
                 WHERE r.reportID = ? AND r.barangayID = ? AND " . csOverdueDueSQL("r") . "
                 FOR UPDATE"
            );
            $member = $conn->prepare("SELECT userID FROM reports WHERE reportID = ? AND barangayID = ? FOR UPDATE");
            $update = $conn->prepare(
                "UPDATE reports SET statusID = 'STAT004'
                 WHERE reportID = ? AND barangayID = ? AND statusID IN ('STAT001', 'STAT002')"
            );
            $history = $conn->prepare(
                "INSERT INTO reporthistory (historyID, reportID, userID, statusID, remarks, dateChanged)
                 VALUES (?, ?, ?, 'STAT004', ?, ?)"
            );
            $notify = $conn->prepare(
                "INSERT INTO notification (notifID, userID, reportID, message, isRead) VALUES (?, ?, ?, ?, 0)"
            );
            $remarks = "Automatically marked Overdue because the expected completion date passed.";

            foreach ($candidates as $reportID) {
                // A confirmed duplicate follows its main report: never checked on its own.
                if (isset($links[$reportID])) {
                    continue;
                }
                // A repeat report follows the first report at that place.
                $cycle = $cycles[$reportID] ?? ["originalID" => $reportID, "isOriginal" => true, "cycleReportIDs" => [$reportID]];
                if (!$cycle["isOriginal"]) {
                    continue;
                }

                // Still due now (another request may have handled it meanwhile)?
                $lock->bind_param("ss", $reportID, $barangayID);
                $lock->execute();
                if (!$lock->get_result()->fetch_assoc()) {
                    continue;
                }

                $cycleChanged = [];
                foreach ($cycle["cycleReportIDs"] as $id) {
                    $id = (string) $id;
                    if ($id !== $reportID && isset($links[$id])) {
                        continue; // confirmed duplicates are synced below, from their own main report
                    }
                    $member->bind_param("ss", $id, $barangayID);
                    $member->execute();
                    $resident = (string) ($member->get_result()->fetch_assoc()["userID"] ?? "");

                    $update->bind_param("ss", $id, $barangayID);
                    $update->execute();
                    if ($update->affected_rows !== 1) {
                        continue;
                    }

                    $historyID = "H" . bin2hex(random_bytes(16));
                    $now = csDbNow();
                    $history->bind_param("sssss", $historyID, $id, $actor, $remarks, $now);
                    $history->execute();

                    if ($resident !== "") {
                        $notifID = "N" . bin2hex(random_bytes(16));
                        $message = "Your report " . $id . " is now Overdue because its expected completion date has passed.";
                        $notify->bind_param("ssss", $notifID, $resident, $id, $message);
                        $notify->execute();
                    }

                    $cycleChanged[] = $id;
                }

                // Confirmed duplicates of the reports that changed follow them (status and date).
                foreach ($cycleChanged as $id) {
                    $changed[] = $id;
                    foreach (csSyncLinkedDuplicates($conn, $barangayID, $id, $actor) as $dupID) {
                        $changed[] = $dupID;
                    }
                }
            }

            $lock->close();
            $member->close();
            $update->close();
            $history->close();
            $notify->close();

            $conn->commit();
        } catch (Throwable $error) {
            try {
                $conn->rollback();
            } catch (Throwable $ignored) {
            }
            throw $error;
        }

        return array_values(array_unique($changed));
    }

    /**
     * Run the check for this barangay at most once per request. Errors are
     * logged, never shown: a page must still open when the check fails.
     */
    function csAutoOverdueCheck(mysqli $conn, string $barangayID, string $actorID = ""): array
    {
        static $done = [];
        if ($barangayID === "" || isset($done[$barangayID])) {
            return [];
        }
        $done[$barangayID] = true;

        try {
            return csRunOverdueCheck($conn, $barangayID, $actorID);
        } catch (Throwable $error) {
            error_log("CitiSense automatic overdue check failed: " . $error->getMessage());
            return [];
        }
    }

    /** Barangays that have at least one report due (for the scheduled job). */
    function csBarangaysWithDueReports(mysqli $conn): array
    {
        $result = $conn->query("SELECT DISTINCT r.barangayID FROM reports r WHERE " . csOverdueDueSQL("r"));
        return array_map("strval", array_column($result->fetch_all(MYSQLI_ASSOC), "barangayID"));
    }
}
