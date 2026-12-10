<?php
/*
 * CitiSense admin — banning and unbanning residents.
 *
 * A ban is a row in `user_bans` (created by partial/schema.php):
 *     active ban  = liftedAt IS NULL
 *     lifted ban  = liftedAt / liftedBy filled in (kept as history)
 * The resident's account, reports, messages and comments are never changed
 * or deleted. No column is added to `users`.
 *
 * ENFORCEMENT
 *   - Database triggers (created here) refuse new reports, report messages,
 *     general messages, announcement comments and report feedback from a
 *     banned resident, whatever app or API sends them. The error message is
 *     CS_BAN_MESSAGE (SQLSTATE 45000).
 *   - The mobile API should also refuse the LOGIN and every authenticated
 *     request of a banned resident with the same message. It is a separate
 *     project; see REDESIGN_NOTES.md ("Banned residents") for the check.
 */

if (!defined("CS_BAN_MESSAGE")) {
    define(
        "CS_BAN_MESSAGE",
        "Your CitiSense account has been banned by the barangay. Please contact your barangay office."
    );
}

if (!function_exists("csEnsureBanTriggers")) {

    /**
     * Which inserts are refused for a banned resident:
     * trigger name => [table, column holding the resident's userID,
     *                  only when senderType = 'resident', timing/event]
     */
    function csBanTriggerDefinitions(): array
    {
        return [
            "cs_ban_guard_reports" => ["reports", "userID", false, "BEFORE INSERT"],
            "cs_ban_guard_report_messages" => ["report_messages", "senderID", true, "BEFORE INSERT"],
            "cs_ban_guard_resident_messages" => ["resident_messages", "senderID", true, "BEFORE INSERT"],
            "cs_ban_guard_announcement_comments" => ["announcement_comments", "senderID", true, "BEFORE INSERT"],
            "cs_ban_guard_report_feedback" => ["report_feedback", "userID", false, "BEFORE INSERT"],
            "cs_ban_guard_report_feedback_update" => ["report_feedback", "userID", false, "BEFORE UPDATE"],
        ];
    }

    /** CREATE TRIGGER statement for one definition. */
    function csBanTriggerSQL(string $name, array $definition): string
    {
        [$table, $column, $residentOnly, $event] = $definition;
        // CONVERT … COLLATE: the tables use different collations (see notes).
        $userExpr = "CONVERT(NEW.`" . $column . "` USING utf8mb4) COLLATE utf8mb4_unicode_ci";
        $condition = "EXISTS (SELECT 1 FROM `user_bans` b WHERE b.`userID` = " . $userExpr . " AND b.`liftedAt` IS NULL)";
        if ($residentOnly) {
            $condition = "NEW.`senderType` = 'resident' AND " . $condition;
        }

        return "CREATE TRIGGER `" . $name . "` " . $event . " ON `" . $table . "` FOR EACH ROW "
            . "BEGIN IF " . $condition . " THEN "
            . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '" . addslashes(CS_BAN_MESSAGE) . "'; "
            . "END IF; END";
    }

    /**
     * Create the missing ban triggers. Returns [name => "ok" | "skipped: …" | "error: …"].
     * Tables that do not exist yet (e.g. report_feedback before the app adds
     * it) are skipped and tried again on a later schema check.
     */
    function csEnsureBanTriggers(mysqli $conn): array
    {
        $status = [];

        try {
            $existing = [];
            $result = $conn->query(
                "SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()"
            );
            foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
                $existing[(string) $row["TRIGGER_NAME"]] = true;
            }

            $columns = [];
            $result = $conn->query(
                "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
            );
            foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
                $columns[(string) $row["TABLE_NAME"]][(string) $row["COLUMN_NAME"]] = true;
            }
        } catch (Throwable $error) {
            error_log("CitiSense ban triggers: " . $error->getMessage());
            return ["*" => "error: " . $error->getMessage()];
        }

        if (!isset($columns["user_bans"])) {
            return ["*" => "skipped: the user_bans table does not exist yet"];
        }

        foreach (csBanTriggerDefinitions() as $name => $definition) {
            [$table, $column, $residentOnly] = $definition;

            if (isset($existing[$name])) {
                $status[$name] = "ok";
                continue;
            }
            if (!isset($columns[$table][$column]) || ($residentOnly && !isset($columns[$table]["senderType"]))) {
                $status[$name] = "skipped: table `" . $table . "` or column `" . $column . "` does not exist";
                continue;
            }

            try {
                $conn->query(csBanTriggerSQL($name, $definition));
                $status[$name] = "ok";
            } catch (Throwable $error) {
                error_log("CitiSense ban trigger " . $name . " failed: " . $error->getMessage());
                $status[$name] = "error: " . $error->getMessage();
            }
        }

        return $status;
    }

    /** The resident's active ban (row of user_bans), or null. */
    function csActiveBan(mysqli $conn, string $userID): ?array
    {
        try {
            $stmt = $conn->prepare(
                "SELECT * FROM user_bans WHERE userID = ? AND liftedAt IS NULL ORDER BY bannedAt DESC LIMIT 1"
            );
            $stmt->bind_param("s", $userID);
            $stmt->execute();
            $ban = $stmt->get_result()->fetch_assoc() ?: null;
            $stmt->close();
            return $ban;
        } catch (Throwable $error) {
            return null; // table not created yet: nobody is banned
        }
    }

    /** SQL condition "resident u has an active ban" ("0" while user_bans does not exist). */
    function csBannedSQL(bool $bansReady = true): string
    {
        return $bansReady
            ? "EXISTS (SELECT 1 FROM user_bans b WHERE b.userID = u.userID AND b.liftedAt IS NULL)"
            : "0";
    }

    /**
     * Number of active and banned residents of a barangay:
     * ["residents" => n, "banned" => n]. Used by the Residents page and
     * admin/report_counts.php (its counters refresh every 20 seconds).
     */
    function csResidentCounts(mysqli $conn, string $barangayID, bool $bansReady = true): array
    {
        $bannedSQL = csBannedSQL($bansReady);
        try {
            $stmt = $conn->prepare(
                "SELECT
                    SUM(CASE WHEN NOT " . $bannedSQL . " THEN 1 ELSE 0 END) AS residents,
                    SUM(CASE WHEN " . $bannedSQL . " THEN 1 ELSE 0 END) AS banned
                 FROM users u
                 WHERE u.barangayID = ? AND u.role = 'resident'"
            );
            $stmt->bind_param("s", $barangayID);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc() ?: [];
            $stmt->close();
        } catch (Throwable $error) {
            if ($bansReady) {
                return csResidentCounts($conn, $barangayID, false); // user_bans not created yet
            }
            throw $error;
        }
        return ["residents" => (int) ($row["residents"] ?? 0), "banned" => (int) ($row["banned"] ?? 0)];
    }

    /** Banned residents of a barangay: [userID => ban row]. */
    function csBannedUsers(mysqli $conn, string $barangayID): array
    {
        try {
            $stmt = $conn->prepare(
                "SELECT b.*, a.firstName AS byFirst, a.lastName AS byLast
                 FROM user_bans b
                 LEFT JOIN users a ON a.userID = b.bannedBy
                 WHERE b.barangayID = ? AND b.liftedAt IS NULL"
            );
            $stmt->bind_param("s", $barangayID);
            $stmt->execute();
            $bans = [];
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $bans[(string) $row["userID"]] = $row;
            }
            $stmt->close();
            return $bans;
        } catch (Throwable $error) {
            return [];
        }
    }
}
