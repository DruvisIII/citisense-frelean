<?php
/*
 * CitiSense admin — works out the points of every report of a barangay.
 *
 * This is the only code that changes points. It is called after the
 * barangay accepts, resolves, rejects or reopens a report, and after a
 * report is linked (or unlinked) as a duplicate; the Dashboard and the
 * Leaderboard page also call it so the numbers are always current.
 *
 * Points are never added on top of what a report already has: each run
 * works out what every report SHOULD have from the reports as they are now
 * (status + duplicate relationship), and only writes the differences.
 * Running it twice changes nothing, so points cannot be doubled, and a
 * report that turns out to be a duplicate simply goes down to the
 * duplicate value (the change is written to points_log).
 *
 * Relationships reuse the existing duplicate code:
 *   - partial/duplicate_links.php   reports linked by the barangay
 *                                   ("Mark as Duplicate")
 *   - partial/report_cycles.php     same type of issue at the same place
 *                                   while the main report is open
 * Point values: csPointValues() in partial/rewards_core.php.
 */

require_once __DIR__ . "/rewards_core.php";
require_once __DIR__ . "/report_cycles.php";
require_once __DIR__ . "/duplicate_links.php";

if (!function_exists("csRecalculatePoints")) {

    /**
     * What every report of the barangay should earn now.
     * @return array<string, array{userID: string, classification: string, mainReportID: ?string, points: int}>
     */
    function csComputeReportPoints(mysqli $conn, string $barangayID): array
    {
        $values = csPointValues();

        $statusNames = [];
        foreach ($conn->query("SELECT statusID, statusName FROM stats")->fetch_all(MYSQLI_ASSOC) as $row) {
            $statusNames[(string) $row["statusID"]] = strtolower(trim((string) $row["statusName"]));
        }

        $stmt = $conn->prepare(
            "SELECT reportID, userID, statusID FROM reports WHERE barangayID = ? ORDER BY dateReported ASC, reportID ASC"
        );
        $stmt->bind_param("s", $barangayID);
        $stmt->execute();
        $reports = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $cycles = csClassifyReportCycles($conn, $barangayID);
        $links = csDuplicateLinkMap($conn, $barangayID);

        // Main report at the top of a chain of links (links never form chains, but be safe).
        $rootOf = static function (string $id) use ($links): string {
            for ($i = 0; $i < 20 && isset($links[$id]); $i++) {
                $id = $links[$id];
            }
            return $id;
        };

        $plan = [];
        foreach ($reports as $report) {
            $id = (string) $report["reportID"];
            $status = $statusNames[(string) $report["statusID"]] ?? "";

            if (isset($links[$id])) {
                $main = $rootOf($links[$id]);
            } elseif (isset($cycles[$id]) && !$cycles[$id]["isOriginal"]) {
                $main = $rootOf((string) $cycles[$id]["originalID"]);
            } else {
                $main = $id;
            }
            $isDuplicate = $main !== $id;

            if ($status === "rejected") {
                $classification = "rejected";
            } elseif ($status === "pending" || $status === "") {
                $classification = "pending";
            } else {
                $classification = $isDuplicate ? "duplicate" : "original";
            }

            $plan[$id] = [
                "userID" => (string) $report["userID"],
                "classification" => $classification,
                "mainReportID" => $isDuplicate ? $main : null,
                "points" => $values[$classification] ?? 0,
                "group" => $main,
            ];
        }

        // One resident earns points once per problem: their best report counts,
        // the others become "repeat" (0). Reports are in submission order, so on
        // a tie the earlier one is kept.
        $best = [];
        foreach ($plan as $id => $entry) {
            if ($entry["points"] <= 0) {
                continue;
            }
            $key = $entry["userID"] . "\0" . $entry["group"];
            if (!isset($best[$key]) || $entry["points"] > $plan[$best[$key]]["points"]) {
                $best[$key] = $id;
            }
        }
        foreach ($plan as $id => &$entry) {
            if ($entry["points"] > 0 && $best[$entry["userID"] . "\0" . $entry["group"]] !== $id) {
                $entry["classification"] = "repeat";
                $entry["points"] = 0;
            }
            unset($entry["group"]);
        }
        unset($entry);

        return $plan;
    }

    /** Reason written to points_log for a change. */
    function csPointsReason(array $entry, ?array $before): string
    {
        $main = $entry["mainReportID"] ?? "";
        switch ($entry["classification"]) {
            case "original":
                return $before && $before["classification"] === "duplicate"
                    ? "No longer a duplicate: counted as a main report"
                    : "Main report accepted";
            case "duplicate":
                return $before && $before["classification"] === "original"
                    ? "Marked as a duplicate of report " . $main
                    : "Duplicate of report " . $main . " accepted";
            case "rejected":
                return "Report not accepted";
            case "pending":
                return "Report back to Pending";
            case "repeat":
                return "Already counted: another report by the same resident about this problem earns the points";
        }
        return "Points updated";
    }

    /**
     * Bring report_points up to date for one barangay. Returns the number of
     * reports whose points changed. Never throws: points must not break the
     * action that called it (the next call fixes anything left over).
     */
    function csRecalculatePoints(mysqli $conn, string $barangayID, string $changedBy = "system"): int
    {
        $lockName = "cs_points_" . substr(sha1($barangayID), 0, 20);
        $locked = false;

        try {
            if ($barangayID === "" || !csEnsureRewardsSchema($conn)) {
                return 0;
            }

            // One recalculation per barangay at a time, so the history is never written twice.
            $stmt = $conn->prepare("SELECT GET_LOCK(?, 10)");
            $stmt->bind_param("s", $lockName);
            $stmt->execute();
            $locked = (int) ($stmt->get_result()->fetch_row()[0] ?? 0) === 1;
            $stmt->close();
            if (!$locked) {
                return 0;
            }

            $plan = csComputeReportPoints($conn, $barangayID);

            $stmt = $conn->prepare(
                "SELECT reportID, userID, classification, mainReportID, points FROM report_points WHERE barangayID = ?"
            );
            $stmt->bind_param("s", $barangayID);
            $stmt->execute();
            $current = [];
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $current[(string) $row["reportID"]] = $row;
            }
            $stmt->close();

            $now = function_exists("csDbNow") ? csDbNow() : date("Y-m-d H:i:s");
            $changes = 0;

            $conn->begin_transaction();

            $upsert = $conn->prepare(
                "INSERT INTO report_points (reportID, userID, barangayID, classification, mainReportID, points, updatedAt)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE userID = VALUES(userID), barangayID = VALUES(barangayID),
                     classification = VALUES(classification), mainReportID = VALUES(mainReportID),
                     points = VALUES(points), updatedAt = VALUES(updatedAt)"
            );
            $log = $conn->prepare(
                "INSERT INTO points_log (reportID, userID, barangayID, pointsChange, pointsAfter, classification, reason, changedBy, createdAt)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $remove = $conn->prepare("DELETE FROM report_points WHERE reportID = ?");

            foreach ($plan as $reportID => $entry) {
                $reportID = (string) $reportID;
                $before = $current[$reportID] ?? null;
                $oldPoints = $before ? (int) $before["points"] : 0;

                if (
                    $before
                    && $before["classification"] === $entry["classification"]
                    && (string) ($before["mainReportID"] ?? "") === (string) ($entry["mainReportID"] ?? "")
                    && $oldPoints === $entry["points"]
                    && (string) $before["userID"] === $entry["userID"]
                ) {
                    continue;
                }

                $upsert->bind_param(
                    "sssssis",
                    $reportID,
                    $entry["userID"],
                    $barangayID,
                    $entry["classification"],
                    $entry["mainReportID"],
                    $entry["points"],
                    $now
                );
                $upsert->execute();
                $changes++;

                $delta = $entry["points"] - $oldPoints;
                if ($delta !== 0) {
                    $reason = csPointsReason($entry, $before);
                    $log->bind_param(
                        "sssiissss",
                        $reportID,
                        $entry["userID"],
                        $barangayID,
                        $delta,
                        $entry["points"],
                        $entry["classification"],
                        $reason,
                        $changedBy,
                        $now
                    );
                    $log->execute();
                }
            }

            // Reports that no longer exist lose their points.
            foreach ($current as $reportID => $before) {
                $reportID = (string) $reportID;
                if (isset($plan[$reportID])) {
                    continue;
                }
                $remove->bind_param("s", $reportID);
                $remove->execute();
                $changes++;

                $oldPoints = (int) $before["points"];
                if ($oldPoints !== 0) {
                    $delta = -$oldPoints;
                    $zero = 0;
                    $classification = "removed";
                    $reason = "Report removed";
                    $userID = (string) $before["userID"];
                    $log->bind_param("sssiissss", $reportID, $userID, $barangayID, $delta, $zero, $classification, $reason, $changedBy, $now);
                    $log->execute();
                }
            }

            $upsert->close();
            $log->close();
            $remove->close();

            $conn->commit();

            // Residents who now have enough points for a reward are told once
            // (rewards_core.php).
            if ($changes > 0) {
                csSyncRewardEligibility($conn, $barangayID);
            }
            return $changes;
        } catch (Throwable $error) {
            try {
                $conn->rollback();
            } catch (Throwable $ignored) {
            }
            error_log("CitiSense points update failed: " . $error->getMessage());
            return 0;
        } finally {
            if ($locked) {
                try {
                    $stmt = $conn->prepare("SELECT RELEASE_LOCK(?)");
                    $stmt->bind_param("s", $lockName);
                    $stmt->execute();
                    $stmt->close();
                } catch (Throwable $ignored) {
                }
            }
        }
    }
}
