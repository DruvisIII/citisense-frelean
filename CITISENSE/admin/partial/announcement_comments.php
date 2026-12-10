<?php
/*
 * CitiSense admin — comments shown directly under each announcement.
 *
 * Comments live in announcement_comments (senderType 'resident' | 'barangay').
 * Residents write theirs in the CitiSense app; the barangay posts from the
 * Announcements page. Used by admin/announcements.php (first render) and
 * admin/announcement_comments_api.php (add / hide / delete / mark as read),
 * so a comment always looks the same however it got on the page.
 *
 * Replies (like Facebook): message_replies links a reply to the comment it
 * answers. Each reply is shown under the comment it answers (any number of
 * levels) and says "Replying to <name>". Deleting a comment keeps its
 * replies: they move up to the nearest comment that still exists (or become
 * top-level) and say "Replying to a comment that was removed".
 *
 * "New" = a visible resident comment newer than both the barangay's last
 * visit to that announcement's comments (message_reads) and the barangay's
 * own latest comment there.
 */

require_once __DIR__ . "/helpers.php";
require_once __DIR__ . "/replies.php";

if (!function_exists("annLoadComments")) {

    /**
     * Comments for the given announcements, oldest first.
     * Returns [announceID => ["comments" => [...flat...], "threads" => [top-level comments, each with "replies" (nested)],
     *                        "total" => int, "residents" => int, "unread" => int]].
     * total and residents count visible comments only; hidden ones are listed for the admin but not counted.
     */
    function annLoadComments(mysqli $conn, string $barangayID, array $announceIDs): array
    {
        $ids = array_values(array_unique(array_map("intval", $announceIDs)));
        $data = [];
        foreach ($ids as $id) {
            $data[$id] = ["comments" => [], "threads" => [], "total" => 0, "residents" => 0, "unread" => 0];
        }
        if (!$ids) {
            return $data;
        }

        $marks = implode(",", array_fill(0, count($ids), "?"));
        $stmt = $conn->prepare(
            "SELECT c.commentID, c.announceID, c.senderType, c.senderID, c.message, c.isHidden, c.created_at,
                    u.firstName, u.lastName, u.profilePic
             FROM announcement_comments c
             LEFT JOIN users u ON u.userID = c.senderID COLLATE utf8mb4_unicode_ci
             WHERE c.announceID IN ($marks)
             ORDER BY c.created_at ASC, c.commentID ASC"
        );
        $stmt->bind_param(str_repeat("i", count($ids)), ...$ids);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $lastRead = annLastReadTimes($conn, $barangayID);

        $lastBarangay = [];
        foreach ($rows as $row) {
            if ($row["senderType"] === "barangay") {
                $lastBarangay[(int) $row["announceID"]] = (string) $row["created_at"];
            }
        }

        foreach ($rows as $row) {
            $id = (int) $row["announceID"];
            $comment = annFormatComment($row);
            $seenUntil = max($lastRead[$id] ?? "", $lastBarangay[$id] ?? "");
            $comment["isNew"] = !$comment["fromBarangay"] && !$comment["hidden"] && $comment["at"] > $seenUntil;

            $data[$id]["comments"][] = $comment;
            if (!$comment["hidden"]) {
                $data[$id]["total"]++;
                if (!$comment["fromBarangay"]) {
                    $data[$id]["residents"]++;
                }
            }
            if ($comment["isNew"]) {
                $data[$id]["unread"]++;
            }
        }

        /* Replies: which comment each one answers (message_replies). */
        $all = [];
        foreach ($data as $entry) {
            foreach ($entry["comments"] as $comment) {
                $all[] = ["announcement_comment", $comment["id"]];
            }
        }
        $links = [];
        foreach (($all ? csReplyParents($conn, $all) : []) as $key => $parent) {
            $links[(int) substr($key, strlen("announcement_comment:"))] = (int) $parent["id"];
        }

        /*
         * A deleted comment keeps its own link (see the "delete" action), so
         * a reply whose parent was removed can still be placed under the
         * nearest comment that exists. Look up the links of removed parents,
         * a few levels up.
         */
        $existing = [];
        foreach ($data as $entry) {
            foreach ($entry["comments"] as $comment) {
                $existing[$comment["id"]] = true;
            }
        }
        for ($round = 0; $round < 10; $round++) {
            $missing = [];
            foreach ($links as $parentID) {
                if (!isset($existing[$parentID]) && !array_key_exists($parentID, $links)) {
                    $missing[$parentID] = ["announcement_comment", $parentID];
                }
            }
            if (!$missing) {
                break;
            }
            $found = csReplyParents($conn, array_values($missing));
            foreach ($missing as $parentID => $item) {
                $links[$parentID] = (int) ($found["announcement_comment:" . $parentID]["id"] ?? 0);
            }
        }

        foreach ($data as &$entry) {
            $byID = [];
            foreach ($entry["comments"] as $index => $comment) {
                $byID[$comment["id"]] = $index;
            }

            foreach ($entry["comments"] as &$comment) {
                // Walk up past removed comments to the nearest one that still exists.
                $parentID = $links[$comment["id"]] ?? 0;
                $removed = false;
                $guard = 0;
                while ($parentID && !isset($byID[$parentID]) && $guard++ < 100) {
                    $removed = true;
                    $parentID = $links[$parentID] ?? 0;
                }
                $comment["parentID"] = isset($byID[$parentID]) ? $parentID : 0;
                $comment["parentRemoved"] = $removed;
            }
            unset($comment);

            foreach ($entry["comments"] as &$comment) {
                $root = $comment["id"];
                $guard = 0;
                while (($up = $entry["comments"][$byID[$root]]["parentID"]) && $guard++ < 100) {
                    $root = $up;
                }
                $comment["rootID"] = $root;
                $comment["replyToName"] = ($comment["parentID"] && !$comment["parentRemoved"])
                    ? $entry["comments"][$byID[$comment["parentID"]]]["name"]
                    : "";
            }
            unset($comment);

            // Each comment with its own replies below it, as many levels as there are.
            $children = [];
            foreach ($entry["comments"] as $comment) {
                $children[$comment["parentID"]][] = $comment["id"];
            }
            $build = static function (int $id, int $depth) use (&$build, &$entry, $byID, $children): array {
                $node = $entry["comments"][$byID[$id]] + ["replies" => []];
                foreach ($children[$id] ?? [] as $childID) {
                    if ($depth < 100) {
                        $node["replies"][] = $build($childID, $depth + 1);
                    }
                }
                return $node;
            };
            $entry["threads"] = [];
            foreach ($children[0] ?? [] as $topID) {
                $entry["threads"][] = $build($topID, 0);
            }
        }
        unset($entry);

        return $data;
    }

    /**
     * New-comment numbers for the whole barangay, from the database only:
     *   total          new comments on all announcements (the "Announcements" menu badge)
     *   byAnnouncement [announceID => new comments]    (the "N new" badge on each announcement)
     *   latest         [announceID => newest comment ID] (lets an open comment list fetch what it lacks)
     *   count          [announceID => comments, hidden ones included] (a lower number means one was deleted)
     * Same rule as annLoadComments(): a visible resident comment posted after
     * both the barangay's last view of that announcement's comments
     * (message_reads) and the barangay's own latest comment there.
     */
    function annUnreadCommentCounts(mysqli $conn, string $barangayID): array
    {
        $out = ["total" => 0, "byAnnouncement" => [], "latest" => [], "count" => []];
        try {
            $stmt = $conn->prepare(
                "SELECT c.commentID, c.announceID, c.senderType, c.isHidden, c.created_at
                 FROM announcement_comments c
                 INNER JOIN announcements a ON a.announceID = c.announceID
                 WHERE a.barangayID = ?
                 ORDER BY c.created_at ASC, c.commentID ASC"
            );
            $stmt->bind_param("s", $barangayID);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            $lastRead = annLastReadTimes($conn, $barangayID);
        } catch (Throwable $error) {
            return $out; // tables not created yet
        }

        $lastBarangay = [];
        foreach ($rows as $row) {
            $id = (int) $row["announceID"];
            $out["latest"][$id] = max($out["latest"][$id] ?? 0, (int) $row["commentID"]);
            $out["count"][$id] = ($out["count"][$id] ?? 0) + 1;
            if ($row["senderType"] === "barangay") {
                $lastBarangay[$id] = (string) $row["created_at"];
            }
        }
        foreach ($rows as $row) {
            $id = (int) $row["announceID"];
            $seenUntil = max($lastRead[$id] ?? "", $lastBarangay[$id] ?? "");
            if ($row["senderType"] !== "barangay" && empty($row["isHidden"]) && (string) $row["created_at"] > $seenUntil) {
                $out["byAnnouncement"][$id] = ($out["byAnnouncement"][$id] ?? 0) + 1;
                $out["total"]++;
            }
        }

        return $out;
    }

    /** [announceID => lastReadAt] for the barangay (when its comments were last viewed). */
    function annLastReadTimes(mysqli $conn, string $barangayID): array
    {
        $times = [];
        $stmt = $conn->prepare(
            "SELECT threadID, lastReadAt FROM message_reads WHERE threadType = 'announcement' AND barangayID = ?"
        );
        $stmt->bind_param("s", $barangayID);
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $times[(int) $row["threadID"]] = (string) $row["lastReadAt"];
        }
        $stmt->close();
        return $times;
    }

    /**
     * Mark the comments of an announcement as viewed UP TO a comment the
     * administrator actually saw (the newest one shown on the page). Comments
     * that arrived later stay new. The mark only moves forward, so viewing an
     * old page never makes seen comments new again.
     */
    function annMarkCommentsReadUpTo(mysqli $conn, string $barangayID, int $announceID, int $upToCommentID): void
    {
        $stmt = $conn->prepare(
            "SELECT created_at FROM announcement_comments WHERE announceID = ? AND commentID = ? LIMIT 1"
        );
        $stmt->bind_param("ii", $announceID, $upToCommentID);
        $stmt->execute();
        $seenAt = (string) ($stmt->get_result()->fetch_assoc()["created_at"] ?? "");
        $stmt->close();
        if ($seenAt === "") {
            return;
        }

        $thread = (string) $announceID;
        $current = annLastReadTimes($conn, $barangayID)[$announceID] ?? "";
        if ($current !== "" && $current >= $seenAt) {
            return;
        }

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("DELETE FROM message_reads WHERE threadType = 'announcement' AND threadID = ? AND barangayID = ?");
            $stmt->bind_param("ss", $thread, $barangayID);
            $stmt->execute();
            $stmt->close();
            $stmt = $conn->prepare("INSERT INTO message_reads (threadType, threadID, barangayID, lastReadAt) VALUES ('announcement', ?, ?, ?)");
            $stmt->bind_param("sss", $thread, $barangayID, $seenAt);
            $stmt->execute();
            $stmt->close();
            $conn->commit();
        } catch (Throwable $error) {
            $conn->rollback();
            throw $error;
        }
    }

    /** One comment (with the replies below it), found by ID. */
    function annFindComment(array $entry, int $commentID): ?array
    {
        $stack = $entry["threads"];
        while ($stack) {
            $node = array_shift($stack);
            if ($node["id"] === $commentID) {
                return $node;
            }
            foreach ($node["replies"] ?? [] as $reply) {
                $stack[] = $reply;
            }
        }
        return null;
    }

    /** IDs of all replies below a comment (replies, their replies, …). */
    function annReplyDescendants(array $entry, int $commentID): array
    {
        $children = [];
        foreach ($entry["comments"] as $comment) {
            if (!empty($comment["parentID"])) {
                $children[$comment["parentID"]][] = $comment["id"];
            }
        }

        $found = [];
        $queue = [$commentID];
        while ($queue) {
            $next = array_shift($queue);
            foreach ($children[$next] ?? [] as $child) {
                if (!in_array($child, $found, true)) {
                    $found[] = $child;
                    $queue[] = $child;
                }
            }
        }
        return $found;
    }

    function annFormatComment(array $row): array
    {
        $fromBarangay = (string) $row["senderType"] === "barangay";
        $name = trim(($row["firstName"] ?? "") . " " . ($row["lastName"] ?? ""));

        return [
            "id" => (int) $row["commentID"],
            "announceID" => (int) $row["announceID"],
            "fromBarangay" => $fromBarangay,
            // Residents' comments link to their record on the Residents page (by user ID).
            "userID" => $fromBarangay ? "" : (string) ($row["senderID"] ?? ""),
            "name" => $name !== "" ? $name : ($fromBarangay ? "Barangay" : "Resident"),
            "avatar" => csMediaUrl($row["profilePic"] ?? ""),
            "message" => (string) $row["message"],
            "at" => (string) $row["created_at"],
            "hidden" => !empty($row["isHidden"]),
            "isNew" => false,
        ];
    }

    /** "No comments yet", "3 comments · 2 from residents", "1 comment · from the barangay" … */
    function annCommentSummary(int $total, int $residents): string
    {
        if ($total === 0) {
            return "No comments yet";
        }

        $text = $total . ($total === 1 ? " comment" : " comments");
        if ($residents === 0) {
            $text .= " · from the barangay";
        } elseif ($residents < $total) {
            $text .= " · " . $residents . " from residents";
        }

        return $text;
    }

    /** One comment as an <li>. */
    function annCommentHtml(array $comment): string
    {
        $classes = "ann-comment"
            . ($comment["fromBarangay"] ? " is-mine" : "")
            . ($comment["hidden"] ? " is-hidden" : "")
            . ($comment["isNew"] ? " is-new" : "");

        if ($comment["avatar"] !== "") {
            // The poster's own picture, the administrator's too (from the Settings page).
            $avatar = '<img src="' . csEscape($comment["avatar"]) . '" alt="">';
        } elseif ($comment["fromBarangay"]) {
            $avatar = '<i class="bi bi-megaphone-fill" aria-hidden="true"></i>';
        } else {
            $avatar = csEscape(strtoupper(mb_substr($comment["name"], 0, 1)));
        }

        $isTop = empty($comment["parentID"]);
        $classes .= $isTop ? "" : " is-reply";

        $html = '<li class="' . $classes . '" data-comment-id="' . $comment["id"] . '"'
            . ($isTop ? ' data-root-id="' . $comment["id"] . '"' : '')
            . (!empty($comment["parentID"]) ? ' data-parent-id="' . (int) $comment["parentID"] . '"' : '') . '>';
        $residentUrl = !$comment["fromBarangay"] && ($comment["userID"] ?? "") !== "" ? csResidentUrl($comment["userID"]) : "";
        if ($residentUrl !== "") {
            // The picture is a second way to the same record: hidden from screen readers and Tab.
            $html .= '<a class="cs-avatar ann-comment-avatar cs-resident-link" href="' . csEscape($residentUrl) . '" tabindex="-1" aria-hidden="true"'
                . ' title="Open ' . csEscape($comment["name"]) . ' on the Residents page">' . $avatar . '</a>';
        } else {
            $html .= '<span class="cs-avatar ann-comment-avatar" aria-hidden="true">' . $avatar . '</span>';
        }
        $html .= '<div class="ann-comment-body">';
        $html .= '<div class="ann-comment-head">';
        if ($residentUrl !== "") {
            $html .= '<a class="cs-resident-link ann-comment-name" href="' . csEscape($residentUrl) . '"'
                . ' title="Open ' . csEscape($comment["name"]) . ' on the Residents page"><strong>' . csEscape($comment["name"]) . '</strong></a>';
        } else {
            $html .= '<strong>' . csEscape($comment["name"]) . '</strong>';
        }
        if ($comment["fromBarangay"]) {
            $html .= '<span class="ann-comment-tag">Barangay</span>';
        }
        if ($comment["isNew"]) {
            $html .= '<span class="ann-comment-tag is-new">New</span>';
        }
        if (!empty($comment["parentRemoved"])) {
            $html .= '<span class="ann-reply-to is-missing"><i class="bi bi-reply" aria-hidden="true"></i>Replying to a comment that was removed</span>';
        } elseif (!empty($comment["replyToName"])) {
            $html .= '<span class="ann-reply-to"><i class="bi bi-caret-right-fill" aria-hidden="true"></i>Replying to ' . csEscape($comment["replyToName"]) . '</span>';
        }
        // data-time / data-now let js/announcements.js keep "2 minutes ago" up to date while the page is open.
        $postedAt = csFromDb($comment["at"]);
        $html .= '<time datetime="' . csEscape($postedAt ? $postedAt->format(DATE_ATOM) : $comment["at"]) . '"'
            . ($postedAt ? ' data-time="' . $postedAt->getTimestamp() . '" data-now="' . time() . '"' : '')
            . ' title="' . csEscape(csDate($comment["at"], "F j, Y · g:i A")) . '">'
            . csEscape(csTimeAgo($comment["at"])) . '</time>';
        $html .= '</div>';
        $html .= '<p>' . nl2br(csEscape($comment["message"])) . '</p>';

        if ($comment["hidden"]) {
            $html .= '<span class="ann-comment-hidden-note"><i class="bi bi-eye-slash" aria-hidden="true"></i> Hidden from residents</span>';
        }

        $html .= '<div class="ann-comment-actions">';
        $html .= '<button type="button" class="ann-comment-action" data-comment-reply="' . $comment["id"] . '"'
            . ' data-root="' . (int) ($comment["rootID"] ?? $comment["id"]) . '" data-name="' . csEscape($comment["name"]) . '">'
            . '<i class="bi bi-reply" aria-hidden="true"></i> Reply</button>';
        if ($comment["fromBarangay"]) {
            $html .= '<button type="button" class="ann-comment-action is-danger" data-comment-delete="' . $comment["id"] . '">'
                . '<i class="bi bi-trash" aria-hidden="true"></i> Delete</button>';
        } else {
            $html .= '<button type="button" class="ann-comment-action" data-comment-hide="' . $comment["id"] . '" data-hidden="' . ($comment["hidden"] ? "0" : "1") . '">'
                . ($comment["hidden"]
                    ? '<i class="bi bi-eye" aria-hidden="true"></i> Show again'
                    : '<i class="bi bi-eye-slash" aria-hidden="true"></i> Hide') . '</button>';
        }
        $html .= '</div>';

        $html .= '</div>';

        // Replies to this comment (empty list when there are none, so new replies have a place).
        $html .= '<ul class="ann-replies" data-replies-for="' . $comment["id"] . '">';
        foreach ($comment["replies"] ?? [] as $reply) {
            $html .= annCommentHtml($reply);
        }
        $html .= '</ul>';

        $html .= '</li>';

        return $html;
    }
}
