<?php
/*
 * CitiSense — report categories and community points (shared file).
 *
 * The SAME file is used by the admin site and by the mobile API:
 *     CITISENSE/admin/partial/rewards_core.php
 *     citisense-mobile/api/rewards_core.php
 * Keep the two copies identical (tools/check_shared_files.sh checks this),
 * so both sides add the same categories and rank residents the same way.
 *
 * POINT VALUES: change them only in csPointValues() below.
 *
 * Who gets points (worked out by the admin site, partial/points.php, every
 * time a report is accepted, rejected, reopened or linked as a duplicate):
 *   - original  the main report about a problem ............ "original" points
 *   - duplicate a report about a problem already reported
 *               (linked by the barangay, or same type of issue
 *               at the same place while the main one is open) "duplicate" points
 *   - pending   not reviewed yet ................................ 0
 *   - rejected  rejected by the barangay ........................ 0
 *   - repeat    the same resident already earns points for
 *               this problem with another report ................ 0
 * Each report has ONE row in report_points (primary key reportID), so a
 * report can never be counted twice. Every change is written to points_log
 * (+10, -7, ...) so totals can always be explained.
 *
 * Tables (created if missing, nothing existing is changed):
 *   report_points  current points of each report
 *   points_log     history of every change
 * Category rows that are missing are added to the existing categories table.
 */

if (!function_exists("csPointValues")) {

    /** Points per kind of report. The ONLY place to change point values. */
    function csPointValues(): array
    {
        return [
            "original" => 10,
            "duplicate" => 3,
        ];
    }

    /** Plain-language name of each classification (app and admin). */
    function csPointClassLabel(string $classification): string
    {
        return [
            "original" => "Main report",
            "duplicate" => "Duplicate report",
            "pending" => "Waiting for review",
            "rejected" => "Not accepted",
            "repeat" => "Already counted",
        ][$classification] ?? "Not counted";
    }

    /**
     * Categories that must exist. Existing rows (matched by name) are kept
     * as they are; a missing one is added with the preferred ID, or the
     * next free CATE### ID if that one is taken.
     * Blocked Drainage keeps CATE002, the ID it had before.
     * The AI photo check only knows Waste Accumulation and Potholes; the
     * categories below are chosen by the resident.
     */
    function csReportCategoryCatalog(): array
    {
        return [
            ["id" => "CATE002", "name" => "Blocked Drainage"],
            ["id" => "CATE005", "name" => "Flooding"],
            ["id" => "CATE006", "name" => "Blocked Pathways"],
            ["id" => "CATE007", "name" => "Damaged Electrical Posts"],
            ["id" => "CATE008", "name" => "Noise Disturbance"],
        ];
    }

    /** Add missing categories and the points tables. Safe to call often. */
    function csEnsureRewardsSchema(mysqli $conn): bool
    {
        static $done = false;

        if ($done) {
            return true;
        }

        try {
            $existing = [];
            $names = [];
            $result = $conn->query("SELECT categoryID, categoryName FROM categories");
            while ($row = $result->fetch_assoc()) {
                $existing[strtoupper((string) $row["categoryID"])] = true;
                $names[strtolower(trim((string) $row["categoryName"]))] = true;
            }

            $insert = null;
            foreach (csReportCategoryCatalog() as $category) {
                if (isset($names[strtolower($category["name"])])) {
                    continue;
                }

                $id = $category["id"];
                $number = 5;
                while (isset($existing[$id])) {
                    $id = sprintf("CATE%03d", $number++);
                }

                $insert ??= $conn->prepare("INSERT INTO categories (categoryID, categoryName) VALUES (?, ?)");
                $insert->bind_param("ss", $id, $category["name"]);
                $insert->execute();
                $existing[$id] = true;
                $names[strtolower($category["name"])] = true;
            }
            $insert?->close();

            $conn->query(
                "CREATE TABLE IF NOT EXISTS `report_points` (
                    `reportID` varchar(50) NOT NULL,
                    `userID` varchar(50) NOT NULL,
                    `barangayID` varchar(50) NOT NULL,
                    `classification` varchar(20) NOT NULL,
                    `mainReportID` varchar(50) DEFAULT NULL,
                    `points` int(11) NOT NULL DEFAULT 0,
                    `updatedAt` datetime NOT NULL,
                    PRIMARY KEY (`reportID`),
                    KEY `idx_report_points_user` (`userID`),
                    KEY `idx_report_points_barangay` (`barangayID`, `userID`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            $conn->query(
                "CREATE TABLE IF NOT EXISTS `points_log` (
                    `logID` int(11) NOT NULL AUTO_INCREMENT,
                    `reportID` varchar(50) NOT NULL,
                    `userID` varchar(50) NOT NULL,
                    `barangayID` varchar(50) NOT NULL,
                    `pointsChange` int(11) NOT NULL,
                    `pointsAfter` int(11) NOT NULL,
                    `classification` varchar(20) NOT NULL,
                    `reason` varchar(255) NOT NULL,
                    `changedBy` varchar(50) NOT NULL,
                    `createdAt` datetime NOT NULL,
                    PRIMARY KEY (`logID`),
                    KEY `idx_points_log_user` (`userID`, `createdAt`),
                    KEY `idx_points_log_report` (`reportID`),
                    KEY `idx_points_log_barangay` (`barangayID`, `createdAt`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            return $done = true;
        } catch (Throwable $error) {
            error_log("CitiSense rewards schema failed: " . $error->getMessage());
            return false;
        }
    }

    /** True when a table exists (used for optional tables such as user_bans). */
    function csRewardsTableExists(mysqli $conn, string $table): bool
    {
        $stmt = $conn->prepare(
            "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1"
        );
        $stmt->bind_param("s", $table);
        $stmt->execute();
        $found = (bool) $stmt->get_result()->fetch_row();
        $stmt->close();
        return $found;
    }

    /**
     * Ranking of the residents of a barangay with points, best first.
     * Equal points share a rank (1, 2, 2, 4). Banned residents are left out.
     * Each row: rank, userID, firstName, lastName, profilePic, points,
     * reports (reports that earn points).
     */
    function csPointsLeaderboard(mysqli $conn, string $barangayID): array
    {
        if (!csEnsureRewardsSchema($conn)) {
            return [];
        }

        $banFilter = csRewardsTableExists($conn, "user_bans")
            ? "AND NOT EXISTS (SELECT 1 FROM user_bans b WHERE b.userID = u.userID AND b.liftedAt IS NULL)"
            : "";

        $stmt = $conn->prepare(
            "SELECT u.userID, u.firstName, u.lastName, u.profilePic,
                    SUM(p.points) AS points,
                    SUM(CASE WHEN p.points > 0 THEN 1 ELSE 0 END) AS reports
             FROM report_points p
             INNER JOIN users u ON u.userID = p.userID
             WHERE p.barangayID = ?
               AND LOWER(COALESCE(u.role, 'resident')) <> 'admin'
               $banFilter
             GROUP BY u.userID, u.firstName, u.lastName, u.profilePic
             HAVING SUM(p.points) > 0
             ORDER BY points DESC, u.firstName ASC, u.lastName ASC, u.userID ASC"
        );
        $stmt->bind_param("s", $barangayID);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $rank = 0;
        $previous = null;
        foreach ($rows as $index => &$row) {
            $row["points"] = (int) $row["points"];
            $row["reports"] = (int) $row["reports"];
            if ($row["points"] !== $previous) {
                $rank = $index + 1;
                $previous = $row["points"];
            }
            $row["rank"] = $rank;
        }
        unset($row);

        return $rows;
    }

    /**
     * Points history of ONE resident (newest first), from points_log.
     * Only rows of $userID are read; the caller must pass the
     * authenticated user's ID (get_leaderboard.php does).
     * Each row: reportID, categoryName, change, pointsAfter, label, reason, date.
     */
    function csUserPointsHistory(mysqli $conn, string $userID, int $limit = 100): array
    {
        if ($userID === "" || !csEnsureRewardsSchema($conn)) {
            return [];
        }

        $limit = max(1, min($limit, 500));
        $stmt = $conn->prepare(
            "SELECT logID, reportID, pointsChange, pointsAfter, classification, reason, createdAt
             FROM points_log
             WHERE userID = ?
             ORDER BY createdAt DESC, logID DESC
             LIMIT $limit"
        );
        $stmt->bind_param("s", $userID);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        // Type of issue of each report (a separate query: only existing tables are joined).
        $categories = [];
        $ids = array_values(array_unique(array_map(static fn($r) => (string) $r["reportID"], $rows)));
        if ($ids) {
            $marks = implode(",", array_fill(0, count($ids), "?"));
            $stmt = $conn->prepare(
                "SELECT r.reportID, c.categoryName FROM reports r
                 LEFT JOIN categories c ON c.categoryID = r.categoryID
                 WHERE r.userID = ? AND r.reportID IN ($marks)"
            );
            $stmt->bind_param("s" . str_repeat("s", count($ids)), $userID, ...$ids);
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $categories[(string) $row["reportID"]] = (string) ($row["categoryName"] ?? "");
            }
            $stmt->close();
        }

        return array_map(static fn($row) => [
            "reportID" => (string) $row["reportID"],
            "categoryName" => $categories[(string) $row["reportID"]] ?? "",
            "change" => (int) $row["pointsChange"],
            "pointsAfter" => (int) $row["pointsAfter"],
            "label" => csPointClassLabel((string) $row["classification"]),
            "reason" => (string) $row["reason"],
            "date" => (string) $row["createdAt"],
        ], $rows);
    }

    /** Points of each given report: [reportID => ["points", "classification", "label", "mainReportID"]]. */
    function csReportPointsMap(mysqli $conn, array $reportIDs): array
    {
        $reportIDs = array_values(array_unique(array_map("strval", $reportIDs)));
        if (!$reportIDs || !csEnsureRewardsSchema($conn)) {
            return [];
        }

        $map = [];
        foreach (array_chunk($reportIDs, 200) as $chunk) {
            $marks = implode(",", array_fill(0, count($chunk), "?"));
            $stmt = $conn->prepare(
                "SELECT reportID, points, classification, mainReportID FROM report_points WHERE reportID IN ($marks)"
            );
            $stmt->bind_param(str_repeat("s", count($chunk)), ...$chunk);
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $map[(string) $row["reportID"]] = [
                    "points" => (int) $row["points"],
                    "classification" => (string) $row["classification"],
                    "label" => csPointClassLabel((string) $row["classification"]),
                    "mainReportID" => $row["mainReportID"] === null ? null : (string) $row["mainReportID"],
                ];
            }
            $stmt->close();
        }

        return $map;
    }
}
