<?php
// ============================================================
// ANNOUNCEMENT COMMENTS (resident side)
// ------------------------------------------------------------
// POST action=list  userID, announceID
// POST action=add   userID, announceID, message [, parentID]
// POST action=delete userID, announceID, commentID
// Header X-Auth-Token: session token from login.php
//
// Uses the admin website's announcement_comments table:
// residents post with senderType 'resident', barangay officials
// with 'barangay' (from the admin website). Comments the admin
// hid are not shown, except to the resident who wrote them.
// Only residents of the announcement's barangay can read or post.
// Residents can delete only comments they wrote themselves (checked
// here against the logged-in user, never trusted from the app);
// barangay officials' and other residents' comments cannot be deleted.
// ============================================================

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, X-Auth-Token');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/time_helpers.php';
require_once __DIR__ . '/conversation_common.php';
require_once __DIR__ . '/media_common.php';

function comments_respond(bool $success, string $message, int $status = 200, array $extra = []): never
{
    http_response_code($status);
    echo json_encode(['success' => $success, 'message' => $message] + $extra, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    comments_respond(false, 'Invalid request method.', 405);
}

const COMMENT_MAX_LENGTH = 1000;

$action = (string) ($_POST['action'] ?? 'list');
$userID = trim((string) ($_POST['userID'] ?? ''));
$announceID = (int) ($_POST['announceID'] ?? 0);

if ($userID === '' || $announceID <= 0) {
    comments_respond(false, 'Please open the announcement again.', 400);
}

try {
    citisense_require_user($conn, $userID);

    $conn->query(
        "CREATE TABLE IF NOT EXISTS announcement_comments (
            commentID INT(11) NOT NULL AUTO_INCREMENT,
            announceID INT(11) NOT NULL,
            senderType ENUM('resident','barangay') NOT NULL,
            senderID VARCHAR(50) NOT NULL,
            message TEXT NOT NULL,
            isHidden TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (commentID),
            KEY idx_announcement_comments_announce (announceID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    conversation_ensure_utf8mb4($conn, ['announcement_comments']);

    $user = conversation_load_user($conn, $userID);
    if ($user === null) {
        comments_respond(false, 'Your session has expired. Please log in again.', 401);
    }

    // The announcement must be for the resident's own barangay.
    $stmt = $conn->prepare('SELECT announceID, barangayID FROM announcements WHERE announceID = ? LIMIT 1');
    $stmt->bind_param('i', $announceID);
    $stmt->execute();
    $announcement = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$announcement || (string) $announcement['barangayID'] !== (string) $user['barangayID']) {
        comments_respond(false, 'This announcement is no longer available.', 404);
    }

    // ---------------------------------------------------------- add
    if ($action === 'add') {
        $message = conversation_clean_text((string) ($_POST['message'] ?? ''));

        if ($message === '') {
            comments_respond(false, 'Please write a comment first.', 400);
        }
        if (mb_strlen($message) > COMMENT_MAX_LENGTH) {
            comments_respond(false, 'Comments can be up to ' . COMMENT_MAX_LENGTH . ' characters.', 400);
        }

        // Basic spam protection: at most 20 comments per hour.
        $stmt = $conn->prepare(
            "SELECT COUNT(*) AS total FROM announcement_comments
             WHERE senderType = 'resident' AND senderID = ?
               AND created_at >= NOW() - INTERVAL 1 HOUR"
        );
        $stmt->bind_param('s', $userID);
        $stmt->execute();
        $recent = (int) ($stmt->get_result()->fetch_assoc()['total'] ?? 0);
        $stmt->close();

        if ($recent >= 20) {
            comments_respond(false, 'You are commenting too quickly. Please try again later.', 429);
        }

        // Optional reply to another visible comment on the same announcement.
        $parentID = (int) ($_POST['parentID'] ?? 0);
        if ($parentID > 0) {
            $stmt = $conn->prepare(
                'SELECT commentID FROM announcement_comments
                 WHERE commentID = ? AND announceID = ? AND isHidden = 0 LIMIT 1'
            );
            $stmt->bind_param('ii', $parentID, $announceID);
            $stmt->execute();
            $parentFound = (bool) $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$parentFound) {
                comments_respond(false, 'The comment you are replying to was removed.', 404);
            }
        }

        $stmt = $conn->prepare(
            "INSERT INTO announcement_comments (announceID, senderType, senderID, message)
             VALUES (?, 'resident', ?, ?)"
        );
        $stmt->bind_param('iss', $announceID, $userID, $message);
        $stmt->execute();
        $commentID = (int) $conn->insert_id;
        $stmt->close();

        if ($parentID > 0) {
            conversation_save_reply_link($conn, 'announcement_comment', $commentID, 'announcement_comment', $parentID);
        }
    // ------------------------------------------------------- delete
    } elseif ($action === 'delete') {
        $commentID = (int) ($_POST['commentID'] ?? 0);

        $stmt = $conn->prepare(
            'SELECT senderType, senderID FROM announcement_comments
             WHERE commentID = ? AND announceID = ? LIMIT 1'
        );
        $stmt->bind_param('ii', $commentID, $announceID);
        $stmt->execute();
        $comment = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$comment) {
            comments_respond(false, 'Comment not found. It may already have been deleted.', 404);
        }
        // $userID is the logged-in resident (checked by citisense_require_user).
        if ($comment['senderType'] !== 'resident' || (string) $comment['senderID'] !== $userID) {
            comments_respond(false, 'You can only delete comments you wrote.', 403);
        }

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare(
                "DELETE FROM announcement_comments
                 WHERE commentID = ? AND announceID = ?
                   AND senderType = 'resident' AND senderID = ?"
            );
            $stmt->bind_param('iis', $commentID, $announceID, $userID);
            $stmt->execute();
            $deleted = $stmt->affected_rows;
            $stmt->close();

            if ($deleted !== 1) {
                throw new RuntimeException('Comment was not deleted.');
            }

            // The deleted comment is no longer a reply. Replies TO it stay
            // and show "Replying to a comment that was removed", the same
            // rule as messages.
            try {
                $stmt = $conn->prepare(
                    "DELETE FROM message_replies
                     WHERE itemType = 'announcement_comment' AND itemID = ?"
                );
                $stmt->bind_param('i', $commentID);
                $stmt->execute();
                $stmt->close();
            } catch (Throwable $linkError) {
                // No reply table (created by the admin website): nothing to remove.
                error_log('CitiSense comment reply link not removed: ' . $linkError->getMessage());
            }

            $conn->commit();
        } catch (Throwable $deleteError) {
            $conn->rollback();
            throw $deleteError;
        }
    } elseif ($action !== 'list') {
        comments_respond(false, 'Unknown action.', 400);
    }

    // --------------------------------------------------------- list
    $stmt = $conn->prepare(
        "SELECT commentID, senderType, senderID, message, isHidden, created_at
         FROM announcement_comments
         WHERE announceID = ?
           AND (isHidden = 0 OR (senderType = 'resident' AND senderID = ?))
         ORDER BY created_at ASC, commentID ASC"
    );
    $stmt->bind_param('is', $announceID, $userID);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $senderIDs = array_column($rows, 'senderID');
    $names = conversation_user_names($conn, $senderIDs);
    // Each person's CURRENT profile picture, so a new picture also shows
    // on their older comments.
    $pictures = conversation_user_pictures($conn, $senderIDs);
    $parents = conversation_reply_parents(
        $conn,
        'announcement_comment',
        array_map('intval', array_column($rows, 'commentID'))
    );

    $byID = [];
    foreach ($rows as $row) {
        $byID[(int) $row['commentID']] = $row;
    }

    $displayName = static function (array $row) use ($names): string {
        $name = $names[(string) $row['senderID']] ?? '';
        if ($row['senderType'] === 'barangay') {
            return $name !== '' ? $name : 'Barangay Official';
        }
        return $name !== '' ? $name : 'Resident';
    };

    $comments = [];
    foreach ($rows as $row) {
        $id = (int) $row['commentID'];
        $fromBarangay = $row['senderType'] === 'barangay';

        // parentID: the comment this one answers (0 when it is not a reply,
        // or when that comment was removed or hidden).
        $parentID = $parents[$id] ?? 0;
        $replyToName = null;
        $replyToText = null;
        $parentMissing = false;
        if ($parentID > 0 && isset($byID[$parentID])) {
            $parent = $byID[$parentID];
            $replyToName = $displayName($parent);
            $replyToText = conversation_preview((string) $parent['message'], 80);
        } elseif ($parentID > 0) {
            $parentMissing = true;
            $parentID = 0;
        }

        $comments[] = [
            'id' => $id,
            'parentID' => $parentID,
            'fromBarangay' => $fromBarangay,
            'isMine' => !$fromBarangay && (string) $row['senderID'] === $userID,
            'name' => $displayName($row),
            'avatar' => citisense_media_url($pictures[(string) $row['senderID']] ?? ''),
            'message' => (string) $row['message'],
            'hidden' => (int) $row['isHidden'] === 1,
            'replyToName' => $replyToName,
            'replyToText' => $replyToText,
            'parentMissing' => $parentMissing,
            'createdAt' => citisense_iso_time($conn, $row['created_at']),
        ];
    }

    $doneMessage = [
        'add' => 'Your comment was posted.',
        'delete' => 'Comment deleted.',
    ][$action] ?? 'Comments loaded.';

    comments_respond(true, $doneMessage, 200, [
        'serverTime' => citisense_server_time($conn),
        'data' => $comments,
    ]);
} catch (Throwable $e) {
    error_log('CitiSense announcement comments error: ' . $e->getMessage());
    comments_respond(false, 'Something went wrong. Please try again later.', 500);
}
