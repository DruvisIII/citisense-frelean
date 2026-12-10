<?php
/*
 * CitiSense admin — report counts shared by the Dashboard summary, the
 * "Reports need your attention" box, the sidebar badge and report_counts.php.
 *
 * Same counting rules as the Reports page tabs (admin/reports.php):
 *   - every report of the barangay is counted once, under its current status;
 *   - confirmed duplicates (marked on Possible Duplicates) are NOT counted:
 *     they are listed inside their main report, not as separate reports;
 *   - "total" = the Reports page's All tab (all statuses, Rejected included);
 *   - "new"   = Pending reports: submitted by a resident and not yet accepted,
 *               rejected or marked as a duplicate by an administrator. This is
 *               the Reports page's New tab, and the number shown in "Reports
 *               need your attention" and beside Reports in the menu.
 * Counts are read from the database on every call (nothing is cached).
 */

require_once __DIR__ . "/helpers.php";
require_once __DIR__ . "/duplicate_links.php";

if (!function_exists("csReportCounts")) {

    /**
     * SQL condition that leaves out confirmed duplicates, with its parameters.
     * @return array{0: string, 1: string, 2: array} [sql, types, params]
     */
    function csMainReportsCondition(mysqli $conn, string $barangayID, string $alias = "r"): array
    {
        $dupIDs = array_map("strval", array_keys(csDuplicateLinkMap($conn, $barangayID)));
        if (!$dupIDs) {
            return ["1 = 1", "", []];
        }
        return [
            $alias . ".reportID NOT IN (" . implode(",", array_fill(0, count($dupIDs), "?")) . ")",
            str_repeat("s", count($dupIDs)),
            $dupIDs,
        ];
    }

    /**
     * @return array{total:int, new:int, pending:int, in-progress:int, overdue:int, resolved:int, rejected:int, duplicates:int}
     */
    function csReportCounts(mysqli $conn, string $barangayID): array
    {
        [$mainSQL, $mainTypes, $mainParams] = csMainReportsCondition($conn, $barangayID);

        $stmt = $conn->prepare(
            "SELECT LOWER(TRIM(s.statusName)) AS status, COUNT(*) AS total
             FROM reports r
             INNER JOIN stats s ON s.statusID = r.statusID
             WHERE r.barangayID = ? AND $mainSQL
             GROUP BY LOWER(TRIM(s.statusName))"
        );
        $params = [$barangayID, ...$mainParams];
        $stmt->bind_param("s" . $mainTypes, ...$params);
        $stmt->execute();

        $counts = ["total" => 0, "new" => 0, "pending" => 0, "in-progress" => 0, "overdue" => 0, "resolved" => 0, "rejected" => 0];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $key = csStatusSlug($row["status"]);
            $counts["total"] += (int) $row["total"];
            if (array_key_exists($key, $counts)) {
                $counts[$key] += (int) $row["total"];
            }
        }
        $stmt->close();

        $counts["new"] = $counts["pending"];
        $counts["duplicates"] = count($mainParams);

        return $counts;
    }
}
