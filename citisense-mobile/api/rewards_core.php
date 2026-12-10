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
 *   report_points       current points of each report
 *   points_log          history of every change
 *   rewards             rewards a barangay offers (admin Rewards page)
 *   reward_redemptions  every reward a resident claimed (points spent)
 *   reward_eligibility  which rewards a resident was told they can redeem
 *
 * REWARDS: points EARNED (above) rank the leaderboard and never go down
 * when a reward is claimed. Points a resident can SPEND = earned - spent
 * on rewards (csUserPointsBalance). Claims go through csRedeemReward only.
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

            // Rewards. quantity = how many are still left; it can never go
            // below zero (CHECK, and every claim uses "quantity > 0").
            $conn->query(
                "CREATE TABLE IF NOT EXISTS `rewards` (
                    `rewardID` int(11) NOT NULL AUTO_INCREMENT,
                    `barangayID` varchar(50) NOT NULL,
                    `name` varchar(120) NOT NULL,
                    `description` text NOT NULL,
                    `imagePath` varchar(255) DEFAULT NULL,
                    `pointsRequired` int(11) NOT NULL,
                    `quantity` int(11) NOT NULL DEFAULT 0,
                    `oncePerUser` tinyint(1) NOT NULL DEFAULT 1,
                    `isActive` tinyint(1) NOT NULL DEFAULT 1,
                    `createdBy` varchar(50) NOT NULL,
                    `createdAt` datetime NOT NULL,
                    `updatedAt` datetime NOT NULL,
                    PRIMARY KEY (`rewardID`),
                    KEY `idx_rewards_barangay` (`barangayID`, `isActive`),
                    CONSTRAINT `chk_rewards_quantity` CHECK (`quantity` >= 0),
                    CONSTRAINT `chk_rewards_points` CHECK (`pointsRequired` > 0)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            // claimKey is "rewardID|userID" for rewards claimable once per
            // resident (NULL otherwise): the database itself refuses a
            // second claim of the same reward by the same resident.
            $conn->query(
                "CREATE TABLE IF NOT EXISTS `reward_redemptions` (
                    `redemptionID` int(11) NOT NULL AUTO_INCREMENT,
                    `rewardID` int(11) NOT NULL,
                    `userID` varchar(50) NOT NULL,
                    `barangayID` varchar(50) NOT NULL,
                    `rewardName` varchar(120) NOT NULL,
                    `pointsSpent` int(11) NOT NULL,
                    `claimKey` varchar(80) DEFAULT NULL,
                    `createdAt` datetime NOT NULL,
                    PRIMARY KEY (`redemptionID`),
                    UNIQUE KEY `uq_reward_redemptions_claim` (`claimKey`),
                    KEY `idx_reward_redemptions_user` (`userID`, `barangayID`),
                    KEY `idx_reward_redemptions_reward` (`rewardID`, `createdAt`),
                    KEY `idx_reward_redemptions_barangay` (`barangayID`, `createdAt`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            $conn->query(
                "CREATE TABLE IF NOT EXISTS `reward_eligibility` (
                    `userID` varchar(50) NOT NULL,
                    `rewardID` int(11) NOT NULL,
                    `barangayID` varchar(50) NOT NULL,
                    `eligible` tinyint(1) NOT NULL DEFAULT 0,
                    `notifiedAt` datetime DEFAULT NULL,
                    PRIMARY KEY (`userID`, `rewardID`),
                    KEY `idx_reward_eligibility_barangay` (`barangayID`)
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

    // ==============================================================
    // REWARDS
    // ==============================================================

    /** "rewardID|userID" for a once-per-resident reward, else null. */
    function csRewardClaimKey(int $rewardID, string $userID, bool $oncePerUser): ?string
    {
        return $oncePerUser ? $rewardID . "|" . $userID : null;
    }

    /**
     * Points of a resident in their barangay:
     *   earned    = the same total the leaderboard shows
     *   spent     = points spent on rewards
     *   available = what can still be spent (never below 0 when shown;
     *               it can only go negative if the barangay later took
     *               back points that had already been spent)
     */
    function csUserPointsBalance(mysqli $conn, string $userID, string $barangayID): array
    {
        $balance = ["earned" => 0, "spent" => 0, "available" => 0];
        if ($userID === "" || $barangayID === "" || !csEnsureRewardsSchema($conn)) {
            return $balance;
        }

        $stmt = $conn->prepare("SELECT COALESCE(SUM(points), 0) FROM report_points WHERE userID = ? AND barangayID = ?");
        $stmt->bind_param("ss", $userID, $barangayID);
        $stmt->execute();
        $balance["earned"] = (int) $stmt->get_result()->fetch_row()[0];
        $stmt->close();

        $stmt = $conn->prepare("SELECT COALESCE(SUM(pointsSpent), 0) FROM reward_redemptions WHERE userID = ? AND barangayID = ?");
        $stmt->bind_param("ss", $userID, $barangayID);
        $stmt->execute();
        $balance["spent"] = (int) $stmt->get_result()->fetch_row()[0];
        $stmt->close();

        $balance["available"] = $balance["earned"] - $balance["spent"];
        return $balance;
    }

    /**
     * Rewards a resident sees (active rewards of their barangay), each
     * with what the resident can do:
     *   status: "redeemable" | "need_points" | "claimed" | "out_of_stock"
     * Also returns the resident's balance and the rewards they claimed.
     */
    function csRewardsForUser(mysqli $conn, string $userID, string $barangayID): array
    {
        $balance = csUserPointsBalance($conn, $userID, $barangayID);
        $empty = ["balance" => $balance, "rewards" => [], "claims" => []];
        if ($userID === "" || $barangayID === "" || !csEnsureRewardsSchema($conn)) {
            return $empty;
        }

        $claimed = [];
        $claims = [];
        $stmt = $conn->prepare(
            "SELECT redemptionID, rewardID, rewardName, pointsSpent, createdAt
             FROM reward_redemptions WHERE userID = ? AND barangayID = ?
             ORDER BY createdAt DESC, redemptionID DESC"
        );
        $stmt->bind_param("ss", $userID, $barangayID);
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $claimed[(int) $row["rewardID"]] = ($claimed[(int) $row["rewardID"]] ?? 0) + 1;
            $claims[] = [
                "redemptionID" => (int) $row["redemptionID"],
                "rewardID" => (int) $row["rewardID"],
                "rewardName" => (string) $row["rewardName"],
                "pointsSpent" => (int) $row["pointsSpent"],
                "date" => (string) $row["createdAt"],
            ];
        }
        $stmt->close();

        $stmt = $conn->prepare(
            "SELECT rewardID, name, description, imagePath, pointsRequired, quantity, oncePerUser
             FROM rewards WHERE barangayID = ? AND isActive = 1
             ORDER BY pointsRequired ASC, name ASC, rewardID ASC"
        );
        $stmt->bind_param("s", $barangayID);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $rewards = [];
        foreach ($rows as $row) {
            $id = (int) $row["rewardID"];
            $cost = (int) $row["pointsRequired"];
            $left = max(0, (int) $row["quantity"]);
            $once = (int) $row["oncePerUser"] === 1;
            $claimedByMe = $claimed[$id] ?? 0;

            if ($once && $claimedByMe > 0) {
                $status = "claimed";
            } elseif ($left <= 0) {
                $status = "out_of_stock";
            } elseif ($balance["available"] < $cost) {
                $status = "need_points";
            } else {
                $status = "redeemable";
            }

            $rewards[] = [
                "rewardID" => $id,
                "name" => (string) $row["name"],
                "description" => (string) $row["description"],
                "imagePath" => (string) ($row["imagePath"] ?? ""),
                "pointsRequired" => $cost,
                "quantity" => $left,
                "available" => $left > 0,
                "oncePerUser" => $once,
                "claimedByMe" => $claimedByMe,
                "status" => $status,
                "pointsShort" => max(0, $cost - $balance["available"]),
            ];
        }

        return ["balance" => $balance, "rewards" => $rewards, "claims" => $claims];
    }

    /**
     * Claim a reward for $userID (the authenticated resident). Everything is
     * checked again here, inside one transaction:
     *   - the resident's row is locked first, so two claims by the same
     *     resident run one after the other (points cannot be spent twice);
     *   - the reward's row is locked next, so two residents claiming the
     *     last one run one after the other (stock cannot go below zero);
     *   - points, stock and the once-per-resident rule are checked again;
     *   - stock goes down by one and the claim is recorded, or nothing
     *     changes at all.
     * Returns ["success" => bool, "code" => ..., "message" => ..., ...].
     * Codes: redeemed, not_found, inactive, out_of_stock, already_claimed,
     *        not_enough_points, not_allowed, error.
     */
    function csRedeemReward(mysqli $conn, string $userID, int $rewardID): array
    {
        $fail = static fn(string $code, string $message, array $extra = []): array =>
            ["success" => false, "code" => $code, "message" => $message] + $extra;

        if ($userID === "" || $rewardID <= 0 || !csEnsureRewardsSchema($conn)) {
            return $fail("not_found", "This reward is no longer available.");
        }

        // One claim per resident at a time, even if the users table does not
        // support row locks (the reward row lock below covers the stock).
        $lockName = "cs_redeem_" . substr(sha1($userID), 0, 20);
        $stmt = $conn->prepare("SELECT GET_LOCK(?, 10)");
        $stmt->bind_param("s", $lockName);
        $stmt->execute();
        $locked = (int) ($stmt->get_result()->fetch_row()[0] ?? 0) === 1;
        $stmt->close();
        if (!$locked) {
            return $fail("error", "We could not redeem this reward right now. No points were used. Please try again.");
        }

        try {
            $conn->begin_transaction();

            $stmt = $conn->prepare("SELECT userID, barangayID, role FROM users WHERE userID = ? LIMIT 1 FOR UPDATE");
            $stmt->bind_param("s", $userID);
            $stmt->execute();
            $user = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$user || strtolower((string) ($user["role"] ?? "resident")) === "admin") {
                $conn->rollback();
                return $fail("not_allowed", "Only residents can redeem rewards.");
            }
            $barangayID = (string) $user["barangayID"];

            $stmt = $conn->prepare(
                "SELECT rewardID, barangayID, name, pointsRequired, quantity, oncePerUser, isActive
                 FROM rewards WHERE rewardID = ? LIMIT 1 FOR UPDATE"
            );
            $stmt->bind_param("i", $rewardID);
            $stmt->execute();
            $reward = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$reward || (string) $reward["barangayID"] !== $barangayID) {
                $conn->rollback();
                return $fail("not_found", "This reward is no longer available.");
            }
            if ((int) $reward["isActive"] !== 1) {
                $conn->rollback();
                return $fail("inactive", "This reward is no longer available.");
            }

            $name = (string) $reward["name"];
            $cost = (int) $reward["pointsRequired"];
            $once = (int) $reward["oncePerUser"] === 1;

            if ($once) {
                $stmt = $conn->prepare("SELECT 1 FROM reward_redemptions WHERE rewardID = ? AND userID = ? LIMIT 1");
                $stmt->bind_param("is", $rewardID, $userID);
                $stmt->execute();
                $already = (bool) $stmt->get_result()->fetch_row();
                $stmt->close();
                if ($already) {
                    $conn->rollback();
                    return $fail("already_claimed", "You already claimed " . $name . ".");
                }
            }

            if ((int) $reward["quantity"] <= 0) {
                $conn->rollback();
                return $fail("out_of_stock", "Sorry, " . $name . " is out of stock.");
            }

            $balance = csUserPointsBalance($conn, $userID, $barangayID);
            if ($balance["available"] < $cost) {
                $conn->rollback();
                $short = $cost - $balance["available"];
                return $fail(
                    "not_enough_points",
                    "You need " . $short . " more point" . ($short === 1 ? "" : "s") . " to redeem " . $name . ".",
                    ["balance" => $balance]
                );
            }

            // Stock down by one; "quantity > 0" makes it impossible to go below zero.
            $stmt = $conn->prepare("UPDATE rewards SET quantity = quantity - 1, updatedAt = NOW() WHERE rewardID = ? AND quantity > 0");
            $stmt->bind_param("i", $rewardID);
            $stmt->execute();
            $taken = $stmt->affected_rows === 1;
            $stmt->close();
            if (!$taken) {
                $conn->rollback();
                return $fail("out_of_stock", "Sorry, " . $name . " is out of stock.");
            }

            $claimKey = csRewardClaimKey($rewardID, $userID, $once);
            $stmt = $conn->prepare(
                "INSERT INTO reward_redemptions (rewardID, userID, barangayID, rewardName, pointsSpent, claimKey, createdAt)
                 VALUES (?, ?, ?, ?, ?, ?, NOW())"
            );
            $stmt->bind_param("isssis", $rewardID, $userID, $barangayID, $name, $cost, $claimKey);
            $stmt->execute();
            $redemptionID = (int) $conn->insert_id;
            $stmt->close();

            $conn->commit();
        } catch (mysqli_sql_exception $error) {
            try {
                $conn->rollback();
            } catch (Throwable $ignored) {
            }
            if ((int) $error->getCode() === 1062) { // duplicate claimKey: claimed at the same moment
                return $fail("already_claimed", "You already claimed this reward.");
            }
            error_log("CitiSense reward redemption failed: " . $error->getMessage());
            return $fail("error", "We could not redeem this reward right now. No points were used. Please try again.");
        } catch (Throwable $error) {
            try {
                $conn->rollback();
            } catch (Throwable $ignored) {
            }
            error_log("CitiSense reward redemption failed: " . $error->getMessage());
            return $fail("error", "We could not redeem this reward right now. No points were used. Please try again.");
        } finally {
            try {
                $release = $conn->prepare("SELECT RELEASE_LOCK(?)");
                $release->bind_param("s", $lockName);
                $release->execute();
                $release->close();
            } catch (Throwable $ignored) {
            }
        }

        // Spending points can change which other rewards the resident can redeem.
        csSyncRewardEligibility($conn, $barangayID, [$userID]);

        return [
            "success" => true,
            "code" => "redeemed",
            "message" => "You redeemed " . $name . " for " . $cost . " points.",
            "redemptionID" => $redemptionID,
            "rewardName" => $name,
            "pointsSpent" => $cost,
            "balance" => csUserPointsBalance($conn, $userID, $barangayID),
        ];
    }

    /**
     * Tell residents when they have just reached enough points for a reward
     * (one notification listing the rewards; it goes to the app's
     * Notifications and, through push_dispatch.php, to the phone).
     *
     * Each resident/reward pair remembers whether the resident was already
     * told (reward_eligibility). A notification is only written when a pair
     * changes from "not enough points" to "enough points", and the change is
     * claimed with a single UPDATE/INSERT, so two runs at the same moment
     * cannot both notify. When the resident spends points (or loses points)
     * and drops below the requirement, the pair is reset, so reaching it
     * again later is announced again. Rewards that are inactive or out of
     * stock are skipped (their pairs are left as they are).
     *
     * $userIDs: only these residents (null = every resident of the barangay).
     * Never throws: it must not break the action that called it.
     */
    function csSyncRewardEligibility(mysqli $conn, string $barangayID, ?array $userIDs = null): int
    {
        try {
            if ($barangayID === "" || !csEnsureRewardsSchema($conn)) {
                return 0;
            }

            $stmt = $conn->prepare(
                "SELECT rewardID, name, pointsRequired, oncePerUser FROM rewards
                 WHERE barangayID = ? AND isActive = 1 AND quantity > 0
                 ORDER BY pointsRequired ASC, name ASC"
            );
            $stmt->bind_param("s", $barangayID);
            $stmt->execute();
            $rewards = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            if (!$rewards) {
                return 0;
            }

            $filter = "";
            $types = "s";
            $params = [$barangayID];
            if ($userIDs !== null) {
                $userIDs = array_values(array_unique(array_filter(array_map("strval", $userIDs), "strlen")));
                if (!$userIDs) {
                    return 0;
                }
                $filter = " AND userID IN (" . implode(",", array_fill(0, count($userIDs), "?")) . ")";
                $types .= str_repeat("s", count($userIDs));
                $params = array_merge($params, $userIDs);
            }

            $sum = static function (string $sql) use ($conn, $types, $params): array {
                $stmt = $conn->prepare($sql);
                $stmt->bind_param($types, ...$params);
                $stmt->execute();
                $out = [];
                foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as [$id, $value]) {
                    $out[(string) $id] = (int) $value;
                }
                $stmt->close();
                return $out;
            };
            $earned = $sum("SELECT userID, SUM(points) FROM report_points WHERE barangayID = ?$filter GROUP BY userID");
            $spent = $sum("SELECT userID, SUM(pointsSpent) FROM reward_redemptions WHERE barangayID = ?$filter GROUP BY userID");

            $claimed = [];
            $stmt = $conn->prepare("SELECT DISTINCT userID, rewardID FROM reward_redemptions WHERE barangayID = ?$filter");
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as [$id, $rewardID]) {
                $claimed[$id . "|" . $rewardID] = true;
            }
            $stmt->close();

            $known = [];
            $stmt = $conn->prepare("SELECT userID, rewardID, eligible FROM reward_eligibility WHERE barangayID = ?$filter");
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as [$id, $rewardID, $eligible]) {
                $known[$id . "|" . $rewardID] = (int) $eligible === 1;
            }
            $stmt->close();

            // Residents only (admins never redeem).
            $stmt = $conn->prepare(
                "SELECT userID FROM users WHERE barangayID = ? AND LOWER(COALESCE(role, 'resident')) <> 'admin'$filter"
            );
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $residents = array_map("strval", array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), "userID"));
            $stmt->close();

            $markOn = $conn->prepare(
                "UPDATE reward_eligibility SET eligible = 1, notifiedAt = NOW() WHERE userID = ? AND rewardID = ? AND eligible = 0"
            );
            $insertOn = $conn->prepare(
                "INSERT IGNORE INTO reward_eligibility (userID, rewardID, barangayID, eligible, notifiedAt) VALUES (?, ?, ?, 1, NOW())"
            );
            $markOff = $conn->prepare(
                "INSERT INTO reward_eligibility (userID, rewardID, barangayID, eligible) VALUES (?, ?, ?, 0)
                 ON DUPLICATE KEY UPDATE eligible = 0"
            );
            $notify = $conn->prepare(
                "INSERT INTO notification (notifID, userID, reportID, message, isRead) VALUES (?, ?, NULL, ?, 0)"
            );

            $notified = 0;
            foreach ($residents as $resident) {
                $available = ($earned[$resident] ?? 0) - ($spent[$resident] ?? 0);
                $newlyEligible = [];

                foreach ($rewards as $reward) {
                    $rewardID = (int) $reward["rewardID"];
                    $key = $resident . "|" . $rewardID;
                    $claimedIt = (int) $reward["oncePerUser"] === 1 && isset($claimed[$key]);
                    $eligible = !$claimedIt && $available >= (int) $reward["pointsRequired"];
                    $wasEligible = $known[$key] ?? false;

                    if ($eligible && !$wasEligible) {
                        if (array_key_exists($key, $known)) {
                            $markOn->bind_param("si", $resident, $rewardID);
                            $markOn->execute();
                            $won = $markOn->affected_rows === 1;
                        } else {
                            $insertOn->bind_param("sis", $resident, $rewardID, $barangayID);
                            $insertOn->execute();
                            $won = $insertOn->affected_rows === 1;
                        }
                        if ($won) {
                            $newlyEligible[] = (string) $reward["name"];
                        }
                    } elseif (!$eligible && $wasEligible) {
                        $markOff->bind_param("sis", $resident, $rewardID, $barangayID);
                        $markOff->execute();
                    }
                }

                if ($newlyEligible) {
                    $notifID = "N" . bin2hex(random_bytes(16));
                    $message = csRewardEligibleMessage($newlyEligible);
                    $notify->bind_param("sss", $notifID, $resident, $message);
                    $notify->execute();
                    $notified++;
                }
            }

            $markOn->close();
            $insertOn->close();
            $markOff->close();
            $notify->close();

            return $notified;
        } catch (Throwable $error) {
            error_log("CitiSense reward eligibility failed: " . $error->getMessage());
            return 0;
        }
    }

    /**
     * Text of the "enough points" notification. The app and push_dispatch.php
     * recognise these notifications by the words "enough points to redeem"
     * (csIsRewardNotification), so keep them in the text.
     */
    function csRewardEligibleMessage(array $names): string
    {
        // Plain quotes: the notification table of an older database may not store “ ”.
        $quoted = array_map(static fn($name) => '"' . $name . '"', $names);
        $list = count($quoted) > 1
            ? implode(", ", array_slice($quoted, 0, -1)) . " and " . end($quoted)
            : $quoted[0];
        return "Good news! You now have enough points to redeem " . $list
            . ". Open Leaderboard, then Rewards, to claim "
            . (count($names) > 1 ? "them." : "it.");
    }

    /** Number of rewards claimed in a barangay (admin live updates). */
    function csRewardClaimCount(mysqli $conn, string $barangayID): int
    {
        if ($barangayID === "" || !csEnsureRewardsSchema($conn)) {
            return 0;
        }
        $stmt = $conn->prepare("SELECT COUNT(*) FROM reward_redemptions WHERE barangayID = ?");
        $stmt->bind_param("s", $barangayID);
        $stmt->execute();
        $count = (int) $stmt->get_result()->fetch_row()[0];
        $stmt->close();
        return $count;
    }

    /** True for the notifications written by csSyncRewardEligibility. */
    function csIsRewardNotification(string $message): bool
    {
        return str_contains(mb_strtolower($message), "enough points to redeem");
    }
}
