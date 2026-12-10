<?php
/*
 * CitiSense — comments under announcements (Announcements page).
 *
 * POST JSON:
 *   { "action": "add",    "announceID": 34, "message": "...", "parentID": 12 }
 *                                                               barangay posts a comment, or (parentID)
 *                                                               a reply to comment 12
 *   { "action": "hide",   "commentID": 12, "hidden": true }      hide / show a resident's comment
 *   { "action": "delete", "commentID": 15 }                      delete one of the barangay's comments;
 *                                                               the replies to it are kept ("moved")
 *   { "action": "read",   "announceID": 34, "upTo": 57 }         mark the comments as seen, up to the
 *                                                               newest one that was shown (57); later
 *                                                               comments stay new
 *   { "action": "since",  "announceID": 34, "after": 57 }        comments newer than 57 (HTML), to add
 *                                                               to an open comment list without reloading;
 *                                                               also the IDs that still exist, so comments
 *                                                               deleted meanwhile leave the list (their
 *                                                               replies stay, see "placed")
 *
 * "read" and "since" also return the new-comment numbers (this announcement
 * and all announcements), so the page badge and the menu badge stay in step.
 *
 * Replies with the updated comment HTML and the announcement's comment
 * summary, so the page can update without reloading. Only announcements of
 * the administrator's own barangay are accepted.
 */

session_start();

header("Content-Type: application/json; charset=UTF-8");

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function commentsResponse(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Allow: POST");
    commentsResponse(405, ["success" => false, "message" => "Invalid request method."]);
}

$adminID = trim((string) ($_SESSION["admin_id"] ?? ""));
$barangayID = trim((string) ($_SESSION["barangay_id"] ?? ""));

if ($adminID === "" || $barangayID === "") {
    commentsResponse(401, ["success" => false, "message" => "Your session has expired. Please log in again."]);
}

$input = json_decode(file_get_contents("php://input"), true);

if (!is_array($input)) {
    commentsResponse(400, ["success" => false, "message" => "Invalid request data."]);
}

$action = (string) ($input["action"] ?? "");

try {
    require_once __DIR__ . "/../config/database.php";
    require_once __DIR__ . "/partial/schema.php";
    require_once __DIR__ . "/partial/messages.php";
    require_once __DIR__ . "/partial/announcement_comments.php";
    require_once __DIR__ . "/partial/replies.php";

    if (!csEnsureSchema($conn)) {
        commentsResponse(500, ["success" => false, "message" => "The database update is needed before comments can be used."]);
    }

    /** The announcement ID if it belongs to this barangay, else 0. */
    $ownAnnouncement = static function (int $announceID) use ($conn, $barangayID): int {
        $stmt = $conn->prepare("SELECT announceID FROM announcements WHERE announceID = ? AND barangayID = ? LIMIT 1");
        $stmt->bind_param("is", $announceID, $barangayID);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $found ? (int) $found["announceID"] : 0;
    };

    /** The comment (with its announcement) if it belongs to this barangay, else null. */
    $ownComment = static function (int $commentID) use ($conn, $barangayID): ?array {
        $stmt = $conn->prepare(
            "SELECT c.commentID, c.announceID, c.senderType FROM announcement_comments c
             INNER JOIN announcements a ON a.announceID = c.announceID
             WHERE c.commentID = ? AND a.barangayID = ?
             LIMIT 1"
        );
        $stmt->bind_param("is", $commentID, $barangayID);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $found ?: null;
    };

    /** Summary text and one comment's HTML for the response. */
    $respond = static function (int $announceID, string $message, ?int $commentID = null, array $extra = []) use ($conn, $barangayID): void {
        $data = annLoadComments($conn, $barangayID, [$announceID])[$announceID];
        $comment = $commentID !== null ? annFindComment($data, $commentID) : null;
        commentsResponse(200, [
            "success" => true,
            "message" => $message,
            "summary" => annCommentSummary($data["total"], $data["residents"]),
            "count" => count($data["comments"]),
            "html" => $comment ? annCommentHtml($comment) : "",
            "rootID" => $comment ? (int) $comment["rootID"] : 0,
            "parentID" => $comment ? (int) $comment["parentID"] : 0,
        ] + $extra);
    };

    /* -------------------------------------------------------------- add */
    if ($action === "add") {
        $announceID = $ownAnnouncement((int) ($input["announceID"] ?? 0));
        $message = trim((string) ($input["message"] ?? ""));

        if (!$announceID) {
            commentsResponse(404, ["success" => false, "message" => "Announcement not found in your barangay."]);
        }
        if ($message === "") {
            commentsResponse(400, ["success" => false, "message" => "Please write a comment first."]);
        }
        if (mb_strlen($message) > 2000) {
            commentsResponse(400, ["success" => false, "message" => "The comment is too long. Please keep it under 2,000 characters."]);
        }

        $parent = null;
        $parentID = (int) ($input["parentID"] ?? 0);
        if ($parentID > 0) {
            $parent = $ownComment($parentID);
            if (!$parent || (int) $parent["announceID"] !== $announceID) {
                commentsResponse(404, ["success" => false, "message" => "The comment you are replying to was not found. It may have been deleted."]);
            }
        }

        $stmt = $conn->prepare(
            "INSERT INTO announcement_comments (announceID, senderType, senderID, message) VALUES (?, 'barangay', ?, ?)"
        );
        $stmt->bind_param("iss", $announceID, $adminID, $message);
        $stmt->execute();
        $commentID = (int) $conn->insert_id;
        $stmt->close();

        if ($parent) {
            csSaveReplyLink($conn, "announcement_comment", $commentID, "announcement_comment", (int) $parent["commentID"]);
        }

        // Posting counts as having read the comments that were on the page ("seenUpTo").
        $seenUpTo = (int) ($input["seenUpTo"] ?? 0);
        if ($seenUpTo > 0) {
            annMarkCommentsReadUpTo($conn, $barangayID, $announceID, $seenUpTo);
        }

        $respond($announceID, $parent ? "Your reply was posted." : "Your comment was posted.", $commentID);
    }

    /* ------------------------------------------------------------- hide */
    if ($action === "hide") {
        $comment = $ownComment((int) ($input["commentID"] ?? 0));
        $hidden = !empty($input["hidden"]) ? 1 : 0;

        if (!$comment || $comment["senderType"] !== "resident") {
            commentsResponse(404, ["success" => false, "message" => "Comment not found."]);
        }

        $commentID = (int) $comment["commentID"];
        $stmt = $conn->prepare("UPDATE announcement_comments SET isHidden = ? WHERE commentID = ?");
        $stmt->bind_param("ii", $hidden, $commentID);
        $stmt->execute();
        $stmt->close();

        $respond(
            (int) $comment["announceID"],
            $hidden ? "The comment is now hidden from residents." : "The comment is visible again.",
            $commentID
        );
    }

    /* ----------------------------------------------------------- delete */
    if ($action === "delete") {
        $comment = $ownComment((int) ($input["commentID"] ?? 0));

        if (!$comment || $comment["senderType"] !== "barangay") {
            commentsResponse(404, ["success" => false, "message" => "Comment not found."]);
        }

        $commentID = (int) $comment["commentID"];
        $announceID = (int) $comment["announceID"];

        // Only this comment is deleted. Its replies stay (with their own replies): they move up
        // to the nearest comment that still exists and say "Replying to a comment that was removed".
        // The deleted comment's own reply link is kept so that place can still be found.
        $stmt = $conn->prepare("DELETE FROM announcement_comments WHERE commentID = ?");
        $stmt->bind_param("i", $commentID);
        $stmt->execute();
        $stmt->close();

        // The replies that answered it, with their new place and heading, so the page updates without reloading.
        $entry = annLoadComments($conn, $barangayID, [$announceID])[$announceID];
        $orphans = [];
        foreach ($entry["comments"] as $other) {
            if (!empty($other["parentRemoved"])) {
                $orphans[] = ["announcement_comment", $other["id"]];
            }
        }
        $links = $orphans ? csReplyParents($conn, $orphans) : [];
        $moved = [];
        foreach ($orphans as [, $otherID]) {
            if ((int) ($links["announcement_comment:" . $otherID]["id"] ?? 0) === $commentID) {
                $full = annFindComment($entry, $otherID);
                $moved[] = [
                    "id" => $otherID,
                    "parentID" => $full ? (int) $full["parentID"] : 0,
                    "html" => $full ? annCommentHtml($full) : "",
                ];
            }
        }

        $respond(
            $announceID,
            $moved ? "Your comment was deleted. The replies to it are kept." : "Your comment was deleted.",
            null,
            ["removed" => [$commentID], "moved" => $moved]
        );
    }

    /* New-comment numbers for the response of "read" and "since". */
    $unreadFor = static function (int $announceID) use ($conn, $barangayID): array {
        $counts = annUnreadCommentCounts($conn, $barangayID);
        return [
            "unread" => (int) ($counts["byAnnouncement"][$announceID] ?? 0),
            "totalUnread" => (int) $counts["total"],
            "latest" => (int) ($counts["latest"][$announceID] ?? 0),
        ];
    };

    /* ------------------------------------------------------------- read */
    if ($action === "read") {
        $announceID = $ownAnnouncement((int) ($input["announceID"] ?? 0));
        if (!$announceID) {
            commentsResponse(404, ["success" => false, "message" => "Announcement not found in your barangay."]);
        }

        // Only what was shown: up to the newest comment the page displayed.
        $upTo = (int) ($input["upTo"] ?? 0);
        if ($upTo > 0) {
            annMarkCommentsReadUpTo($conn, $barangayID, $announceID, $upTo);
        }
        commentsResponse(200, ["success" => true] + $unreadFor($announceID));
    }

    /* ------------------------------------------------------------ since */
    if ($action === "since") {
        $announceID = $ownAnnouncement((int) ($input["announceID"] ?? 0));
        if (!$announceID) {
            commentsResponse(404, ["success" => false, "message" => "Announcement not found in your barangay."]);
        }

        $after = (int) ($input["after"] ?? 0);
        $entry = annLoadComments($conn, $barangayID, [$announceID])[$announceID];
        $items = [];
        foreach ($entry["comments"] as $comment) {
            if ($comment["id"] > $after) {
                $full = annFindComment($entry, $comment["id"]);
                $items[] = [
                    "id" => $comment["id"],
                    "rootID" => (int) $comment["rootID"],
                    "parentID" => (int) $comment["parentID"],
                    "html" => $full ? annCommentHtml($full) : "",
                ];
            }
        }
        // Comments deleted meanwhile (e.g. by a resident in the app): every comment that still
        // exists, and the new place of replies whose comment was removed.
        $ids = [];
        $placed = [];
        foreach ($entry["comments"] as $comment) {
            $ids[] = $comment["id"];
            if (!empty($comment["parentRemoved"]) && $comment["id"] <= $after) {
                $full = annFindComment($entry, $comment["id"]);
                $placed[] = [
                    "id" => $comment["id"],
                    "parentID" => (int) $comment["parentID"],
                    "html" => $full ? annCommentHtml($full) : "",
                ];
            }
        }

        commentsResponse(200, [
            "success" => true,
            "items" => $items,
            "ids" => $ids,
            "placed" => $placed,
            "summary" => annCommentSummary($entry["total"], $entry["residents"]),
            "count" => count($entry["comments"]),
        ] + $unreadFor($announceID));
    }

    commentsResponse(400, ["success" => false, "message" => "Unknown action."]);
} catch (Throwable $error) {
    if (isset($conn) && $conn instanceof mysqli) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }
    }
    error_log("Announcement comments API failed: " . $error->getMessage());
    commentsResponse(500, ["success" => false, "message" => "Something went wrong. Please try again."]);
}
