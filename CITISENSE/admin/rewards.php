<?php
/*
 * CitiSense admin — Rewards.
 *
 * The barangay adds rewards (name, description, photo, points needed, how
 * many are available) that residents redeem with their points in the app
 * (Leaderboard → Rewards). Two tabs:
 *   Rewards  every reward, with how many are left and who claimed it
 *   Claims   every reward a resident claimed (who, what, points, when)
 *
 * Claims are made only by the mobile API (redeem_reward.php), through
 * csRedeemReward() in partial/rewards_core.php, which checks points and
 * stock again inside one database transaction. This page never changes a
 * resident's points; it only manages the rewards. When the stock reaches 0
 * the reward shows as out of stock everywhere; adding stock makes it
 * available again.
 */

session_start();

require_once __DIR__ . "/../config/database.php";

if (!isset($_SESSION["admin_id"])) {
    header("Location: login.php");
    exit;
}

$barangayID = (string) ($_SESSION["barangay_id"] ?? "");
$adminID = (string) $_SESSION["admin_id"];

if ($barangayID === "") {
    die("Barangay ID is missing from the session.");
}

require_once __DIR__ . "/partial/helpers.php";
require_once __DIR__ . "/partial/uploads.php";
require_once __DIR__ . "/partial/rewards_core.php";

$schemaReady = csEnsureRewardsSchema($conn);

const RW_NAME_MAX = 120;
const RW_DESCRIPTION_MAX = 1000;
const RW_POINTS_MAX = 1000000;
const RW_QUANTITY_MAX = 100000;

// Form token: a reward can only be changed from this page.
if (empty($_SESSION["rw_token"])) {
    $_SESSION["rw_token"] = bin2hex(random_bytes(16));
}
$formToken = (string) $_SESSION["rw_token"];

/** Back to the page with a message (shown once). */
function rwRedirect(string $query, string $message, bool $isError = false): void
{
    $_SESSION["rw_flash"] = ["text" => $message, "error" => $isError];
    header("Location: rewards.php" . ($query !== "" ? "?" . $query : ""));
    exit;
}

/** One reward of this barangay, or null. */
function rwFind(mysqli $conn, int $rewardID, string $barangayID): ?array
{
    $stmt = $conn->prepare("SELECT * FROM rewards WHERE rewardID = ? AND barangayID = ? LIMIT 1");
    $stmt->bind_param("is", $rewardID, $barangayID);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** Checked form values, or a plain-language problem. */
function rwFormValues(): array
{
    $name = trim((string) ($_POST["name"] ?? ""));
    $description = trim((string) ($_POST["description"] ?? ""));
    $points = filter_var($_POST["pointsRequired"] ?? "", FILTER_VALIDATE_INT);
    $quantity = filter_var($_POST["quantity"] ?? "", FILTER_VALIDATE_INT);

    if ($name === "" || $description === "") {
        return ["error" => "Please enter the reward's name and description."];
    }
    if (mb_strlen($name) > RW_NAME_MAX) {
        return ["error" => "The name can be up to " . RW_NAME_MAX . " characters."];
    }
    if (mb_strlen($description) > RW_DESCRIPTION_MAX) {
        return ["error" => "The description can be up to " . RW_DESCRIPTION_MAX . " characters."];
    }
    if ($points === false || $points < 1 || $points > RW_POINTS_MAX) {
        return ["error" => "Points required must be a whole number from 1 to " . number_format(RW_POINTS_MAX) . "."];
    }
    if ($quantity === false || $quantity < 0 || $quantity > RW_QUANTITY_MAX) {
        return ["error" => "Available quantity must be a whole number from 0 to " . number_format(RW_QUANTITY_MAX) . "."];
    }

    return [
        "name" => $name,
        "description" => $description,
        "pointsRequired" => (int) $points,
        "quantity" => (int) $quantity,
        "oncePerUser" => !empty($_POST["oncePerUser"]) ? 1 : 0,
        "isActive" => !empty($_POST["isActive"]) ? 1 : 0,
    ];
}

// ==========================================================
// CREATE / UPDATE / ACTIVATE
// ==========================================================
$action = $_SERVER["REQUEST_METHOD"] === "POST" ? (string) ($_POST["action"] ?? "") : "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if ($action === "" && (int) ($_SERVER["CONTENT_LENGTH"] ?? 0) > 0) {
        rwRedirect("", "The photo is too large to upload. Please use a picture of 5 MB or smaller.", true);
    }
    if (!hash_equals($formToken, (string) ($_POST["token"] ?? ""))) {
        rwRedirect("", "This page was open for too long. Please try again.", true);
    }
    if (!$schemaReady) {
        rwRedirect("", "Rewards cannot be saved until the database is ready. Please try again later.", true);
    }
}

if ($action === "create") {
    $values = rwFormValues();
    if (isset($values["error"])) {
        rwRedirect("", $values["error"], true);
    }

    $files = csNormalizeFiles($_FILES["photo"] ?? null);
    $photo = null;
    try {
        if ($files) {
            $photo = csSaveUploadedImage($files[0], "rewards");
        }

        $stmt = $conn->prepare(
            "INSERT INTO rewards (barangayID, name, description, imagePath, pointsRequired, quantity, oncePerUser, isActive, createdBy, createdAt, updatedAt)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())"
        );
        $stmt->bind_param(
            "ssssiiiis",
            $barangayID,
            $values["name"],
            $values["description"],
            $photo,
            $values["pointsRequired"],
            $values["quantity"],
            $values["oncePerUser"],
            $values["isActive"],
            $adminID
        );
        $stmt->execute();
        $stmt->close();
    } catch (RuntimeException $error) {
        rwRedirect("", $error->getMessage(), true);
    } catch (Throwable $error) {
        if ($photo !== null) {
            csDeleteStoredImage($photo, "rewards");
        }
        error_log("CitiSense reward create failed: " . $error->getMessage());
        rwRedirect("", "The reward could not be saved. Please try again.", true);
    }

    csSyncRewardEligibility($conn, $barangayID); // residents who already have enough points are told
    rwRedirect("", "“" . $values["name"] . "” was added. Residents can see it in the app.");
}

if ($action === "update") {
    $rewardID = (int) ($_POST["rewardID"] ?? 0);
    $reward = rwFind($conn, $rewardID, $barangayID);
    if (!$reward) {
        rwRedirect("", "That reward no longer exists.", true);
    }

    $values = rwFormValues();
    if (isset($values["error"])) {
        rwRedirect("", $values["error"], true);
    }

    $files = csNormalizeFiles($_FILES["photo"] ?? null);
    $photo = (string) ($reward["imagePath"] ?? "");
    $newPhoto = null;
    $loadedQuantity = filter_var($_POST["quantityLoaded"] ?? "", FILTER_VALIDATE_INT);

    try {
        if ($files) {
            $newPhoto = csSaveUploadedImage($files[0], "rewards");
        }

        $conn->begin_transaction();

        // Lock the reward so a claim in the app cannot change it half-way.
        $stmt = $conn->prepare("SELECT quantity FROM rewards WHERE rewardID = ? AND barangayID = ? FOR UPDATE");
        $stmt->bind_param("is", $rewardID, $barangayID);
        $stmt->execute();
        $currentQuantity = (int) ($stmt->get_result()->fetch_row()[0] ?? 0);
        $stmt->close();

        // A resident claimed one while this form was open: do not undo it by
        // saving the old number. Ask the administrator to look again.
        $quantity = $values["quantity"];
        if ($loadedQuantity !== false && (int) $loadedQuantity !== $currentQuantity) {
            if ($quantity === (int) $loadedQuantity) {
                $quantity = $currentQuantity; // stock was not edited: keep the current number
            } else {
                $conn->rollback();
                if ($newPhoto !== null) {
                    csDeleteStoredImage($newPhoto, "rewards");
                }
                rwRedirect(
                    "",
                    "While you were editing, residents claimed this reward. Only " . $currentQuantity
                        . " " . ($currentQuantity === 1 ? "is" : "are") . " left now. Please open Edit again and save the new quantity.",
                    true
                );
            }
        }

        $imagePath = $newPhoto ?? ($photo !== "" ? $photo : null);
        $stmt = $conn->prepare(
            "UPDATE rewards
             SET name = ?, description = ?, imagePath = ?, pointsRequired = ?, quantity = ?,
                 oncePerUser = ?, isActive = ?, updatedAt = NOW()
             WHERE rewardID = ? AND barangayID = ?"
        );
        $stmt->bind_param(
            "sssiiiiis",
            $values["name"],
            $values["description"],
            $imagePath,
            $values["pointsRequired"],
            $quantity,
            $values["oncePerUser"],
            $values["isActive"],
            $rewardID,
            $barangayID
        );
        $stmt->execute();
        $stmt->close();
        $conn->commit();
    } catch (RuntimeException $error) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }
        rwRedirect("", $error->getMessage(), true);
    } catch (Throwable $error) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }
        if ($newPhoto !== null) {
            csDeleteStoredImage($newPhoto, "rewards");
        }
        error_log("CitiSense reward update failed: " . $error->getMessage());
        rwRedirect("", "The reward could not be saved. Please try again.", true);
    }

    if ($newPhoto !== null && $photo !== "") {
        csDeleteStoredImage($photo, "rewards"); // the old photo is no longer used
    }

    csSyncRewardEligibility($conn, $barangayID);
    rwRedirect("", "“" . $values["name"] . "” was updated.");
}

if ($action === "toggle") {
    $rewardID = (int) ($_POST["rewardID"] ?? 0);
    $reward = rwFind($conn, $rewardID, $barangayID);
    if (!$reward) {
        rwRedirect("", "That reward no longer exists.", true);
    }
    $active = !empty($_POST["isActive"]) ? 1 : 0;
    $stmt = $conn->prepare("UPDATE rewards SET isActive = ?, updatedAt = NOW() WHERE rewardID = ? AND barangayID = ?");
    $stmt->bind_param("iis", $active, $rewardID, $barangayID);
    $stmt->execute();
    $stmt->close();

    csSyncRewardEligibility($conn, $barangayID);
    rwRedirect(
        "",
        "“" . $reward["name"] . "” is " . ($active ? "active: residents can see and redeem it." : "inactive: residents no longer see it.")
    );
}

$flash = $_SESSION["rw_flash"] ?? null;
unset($_SESSION["rw_flash"]);

// ==========================================================
// DATA
// ==========================================================
$stmt = $conn->prepare("SELECT barangayName FROM barangay WHERE barangayID = ? LIMIT 1");
$stmt->bind_param("s", $barangayID);
$stmt->execute();
$result = $stmt->get_result();
$barangayName = $result->num_rows === 1 ? $result->fetch_assoc()["barangayName"] : "Unknown Barangay";
$stmt->close();

$view = ($_GET["view"] ?? "") === "claims" ? "claims" : "rewards";
$search = mb_substr(trim((string) ($_GET["search"] ?? "")), 0, 100);
$filterReward = max(0, (int) ($_GET["reward"] ?? 0));
$page = max(1, (int) ($_GET["page"] ?? 1));
$perPage = 25;

$rewards = [];
$claimsTotal = 0;
$claims = [];
$claimsAll = 0;
$pointsSpent = 0;

if ($schemaReady) {
    $stmt = $conn->prepare(
        "SELECT r.*,
                (SELECT COUNT(*) FROM reward_redemptions x WHERE x.rewardID = r.rewardID) AS claimed
         FROM rewards r
         WHERE r.barangayID = ?
         ORDER BY r.isActive DESC, r.pointsRequired ASC, r.name ASC, r.rewardID ASC"
    );
    $stmt->bind_param("s", $barangayID);
    $stmt->execute();
    $rewards = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $stmt = $conn->prepare("SELECT COUNT(*), COALESCE(SUM(pointsSpent), 0) FROM reward_redemptions WHERE barangayID = ?");
    $stmt->bind_param("s", $barangayID);
    $stmt->execute();
    [$claimsAll, $pointsSpent] = array_map("intval", $stmt->get_result()->fetch_row());
    $stmt->close();

    // Claims history (newest first), searchable and filterable by reward.
    $where = "rr.barangayID = ?";
    $types = "s";
    $params = [$barangayID];
    if ($filterReward > 0) {
        $where .= " AND rr.rewardID = ?";
        $types .= "i";
        $params[] = $filterReward;
    }
    if ($search !== "" && $view === "claims") {
        $like = "%" . $search . "%";
        $where .= " AND (rr.userID LIKE ? OR rr.rewardName LIKE ? OR CONCAT_WS(' ', u.firstName, u.lastName) LIKE ?)";
        $types .= "sss";
        array_push($params, $like, $like, $like);
    }

    $stmt = $conn->prepare("SELECT COUNT(*) FROM reward_redemptions rr LEFT JOIN users u ON u.userID = rr.userID WHERE $where");
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $claimsTotal = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();

    $download = ($_GET["download"] ?? "") === "csv" && $view === "claims";
    if ($view === "claims") {
        $page = min($page, max(1, (int) ceil($claimsTotal / $perPage)));
        $offset = ($page - 1) * $perPage;
        $limit = $download ? "" : "LIMIT $perPage OFFSET $offset";
        $stmt = $conn->prepare(
            "SELECT rr.redemptionID, rr.rewardID, rr.rewardName, rr.userID, rr.pointsSpent, rr.createdAt,
                    u.firstName, u.lastName, u.profilePic
             FROM reward_redemptions rr
             LEFT JOIN users u ON u.userID = rr.userID
             WHERE $where
             ORDER BY rr.createdAt DESC, rr.redemptionID DESC
             $limit"
        );
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $claims = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}

/** "Ana Cruz", or "Resident USR004" when the name is missing. */
function rwName(array $row): string
{
    $name = trim(($row["firstName"] ?? "") . " " . ($row["lastName"] ?? ""));
    return $name !== "" ? $name : "Resident " . ($row["userID"] ?? "");
}

/** Profile picture, or the resident's initials (same as the Leaderboard page). */
function rwAvatar(array $row): string
{
    $pic = trim((string) ($row["profilePic"] ?? ""));
    $src = $pic !== "" ? csMediaUrl($pic) : "";
    $initials = strtoupper(mb_substr($row["firstName"] ?? "?", 0, 1) . mb_substr($row["lastName"] ?? "", 0, 1));
    $inner = $src !== "" ? '<img src="' . csEscape($src) . '" alt="">' : csEscape($initials);
    return '<span class="cs-avatar lb-history-avatar">' . $inner . "</span>";
}

function rwClaimNumber(int $redemptionID): string
{
    return "#" . str_pad((string) $redemptionID, 5, "0", STR_PAD_LEFT);
}

// Download Claims: the same list (all pages) as a CSV file.
if ($schemaReady && $view === "claims" && ($_GET["download"] ?? "") === "csv") {
    $file = "reward-claims-" . preg_replace("/[^A-Za-z0-9]+/", "-", $barangayName) . "-" . date("Y-m-d") . ".csv";
    header("Content-Type: text/csv; charset=utf-8");
    header('Content-Disposition: attachment; filename="' . $file . '"');
    $out = fopen("php://output", "w");
    fwrite($out, "\xEF\xBB\xBF"); // so Excel reads names with accents correctly
    fputcsv($out, ["Claim", "Date", "Resident", "User ID", "Reward", "Points spent"]);
    foreach ($claims as $row) {
        fputcsv($out, [
            rwClaimNumber((int) $row["redemptionID"]),
            csDate($row["createdAt"], "Y-m-d H:i"),
            rwName($row),
            (string) $row["userID"],
            (string) $row["rewardName"],
            (int) $row["pointsSpent"],
        ]);
    }
    fclose($out);
    exit;
}

$activeRewards = array_values(array_filter($rewards, static fn($r) => (int) $r["isActive"] === 1));
$itemsLeft = array_sum(array_map(static fn($r) => (int) $r["quantity"], $activeRewards));
$rewardNames = [];
foreach ($rewards as $row) {
    $rewardNames[(int) $row["rewardID"]] = (string) $row["name"];
}

$claimPages = max(1, (int) ceil($claimsTotal / $perPage));
$baseQuery = ["view" => "claims", "search" => $search, "reward" => $filterReward ?: ""];

$pageTitle = "Rewards";
$pageStyles = ["users.css", "leaderboard.css", "rewards.css"]; // users.css: tabs, search, avatars; leaderboard.css: header
include __DIR__ . "/partial/head.php";
?>
<body>

<?php include __DIR__ . "/partial/sidebar.php"; ?>

<main class="cs-main" id="main-content">

    <header class="lb-header">
        <div>
            <h1>Rewards</h1>
            <p>
                Add rewards that residents can redeem with the points they earn from accepted reports.
                Residents see them in the CitiSense app, under Leaderboard → Rewards.
            </p>
            <div class="lb-header-actions">
                <span class="cs-location-chip">
                    <i class="bi bi-geo-alt-fill" aria-hidden="true"></i>
                    <?= csEscape($barangayName) ?>
                </span>
                <?php if ($schemaReady): ?>
                    <button type="button" class="cs-btn cs-btn-primary" data-modal-open="rwCreateModal">
                        <i class="bi bi-plus-lg" aria-hidden="true"></i>
                        Add Reward
                    </button>
                <?php endif; ?>
            </div>
        </div>
        <span class="lb-mascot" aria-hidden="true">
            <img src="../css/images/mascot-login.png" alt="">
            <i class="bi bi-gift-fill"></i>
        </span>
    </header>

    <?php if ($flash): ?>
        <div class="cs-alert <?= $flash["error"] ? "cs-alert-error" : "cs-alert-success" ?>" role="<?= $flash["error"] ? "alert" : "status" ?>">
            <i class="bi <?= $flash["error"] ? "bi-exclamation-circle" : "bi-check-circle" ?>" aria-hidden="true"></i>
            <div class="cs-alert-body"><?= csEscape($flash["text"]) ?></div>
        </div>
    <?php endif; ?>

    <?php if (!$schemaReady): ?>
        <div class="cs-alert cs-alert-warning" role="alert">
            <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
            <div class="cs-alert-body">Rewards could not be loaded from the database. Please refresh the page in a moment.</div>
        </div>
    <?php endif; ?>

    <section class="cs-stat-grid lb-stats rw-stats" aria-label="Summary">
        <div class="cs-stat">
            <span class="cs-icon-circle cs-tone-primary"><i class="bi bi-gift" aria-hidden="true"></i></span>
            <span>
                <span class="cs-stat-value"><?= number_format(count($activeRewards)) ?></span>
                <span class="cs-stat-label">Active <?= count($activeRewards) === 1 ? "reward" : "rewards" ?></span>
            </span>
        </div>
        <div class="cs-stat">
            <span class="cs-icon-circle cs-tone-resolved"><i class="bi bi-box-seam" aria-hidden="true"></i></span>
            <span>
                <span class="cs-stat-value"><?= number_format($itemsLeft) ?></span>
                <span class="cs-stat-label">Items left to claim</span>
            </span>
        </div>
        <div class="cs-stat">
            <span class="cs-icon-circle lb-tone-gold"><i class="bi bi-bag-check" aria-hidden="true"></i></span>
            <span>
                <span class="cs-stat-value" data-live-count="rewardClaims"><?= number_format($claimsAll) ?></span>
                <span class="cs-stat-label">Rewards claimed</span>
            </span>
        </div>
        <div class="cs-stat">
            <span class="cs-icon-circle cs-tone-pending"><i class="bi bi-star" aria-hidden="true"></i></span>
            <span>
                <span class="cs-stat-value"><?= number_format($pointsSpent) ?></span>
                <span class="cs-stat-label">Points spent on rewards</span>
            </span>
        </div>
    </section>

    <section class="cs-card lb-main rw-main" data-keep-place>
        <nav class="users-tabs" aria-label="Reward lists">
            <a href="rewards.php"
               class="users-tab<?= $view === "rewards" ? " is-active" : "" ?>"<?= $view === "rewards" ? ' aria-current="page"' : "" ?>>
                <i class="bi bi-gift" aria-hidden="true"></i> Rewards
                <span class="users-tab-count"><?= number_format(count($rewards)) ?></span>
            </a>
            <a href="rewards.php?view=claims"
               class="users-tab<?= $view === "claims" ? " is-active" : "" ?>"<?= $view === "claims" ? ' aria-current="page"' : "" ?>>
                <i class="bi bi-clock-history" aria-hidden="true"></i> Claims History
                <span class="users-tab-count"><?= number_format($claimsAll) ?></span>
            </a>
        </nav>

        <?php if ($view === "rewards"): ?>
            <?php if ($rewards): ?>
                <div class="rw-grid">
                    <?php foreach ($rewards as $reward): ?>
                        <?php
                        $id = (int) $reward["rewardID"];
                        $left = (int) $reward["quantity"];
                        $active = (int) $reward["isActive"] === 1;
                        $claimed = (int) $reward["claimed"];
                        $photo = trim((string) ($reward["imagePath"] ?? ""));
                        $editData = [
                            "rewardID" => $id,
                            "name" => (string) $reward["name"],
                            "description" => (string) $reward["description"],
                            "pointsRequired" => (int) $reward["pointsRequired"],
                            "quantity" => $left,
                            "oncePerUser" => (int) $reward["oncePerUser"] === 1,
                            "isActive" => $active,
                            "photo" => $photo !== "" ? csMediaUrl($photo) : "",
                        ];
                        ?>
                        <article class="rw-card<?= $active ? "" : " is-inactive" ?>">
                            <div class="rw-photo">
                                <?php if ($photo !== ""): ?>
                                    <img src="<?= csEscape(csMediaUrl($photo)) ?>" alt="" loading="lazy">
                                <?php else: ?>
                                    <i class="bi bi-gift" aria-hidden="true"></i>
                                <?php endif; ?>
                                <span class="rw-points"><i class="bi bi-star-fill" aria-hidden="true"></i> <?= number_format((int) $reward["pointsRequired"]) ?> points</span>
                            </div>
                            <div class="rw-body">
                                <div class="rw-badges">
                                    <?php if (!$active): ?>
                                        <span class="cs-badge cs-badge-neutral no-dot">Inactive</span>
                                    <?php elseif ($left <= 0): ?>
                                        <span class="cs-badge cs-badge-rejected no-dot">Out of stock</span>
                                    <?php else: ?>
                                        <span class="cs-badge cs-badge-resolved no-dot">Available</span>
                                    <?php endif; ?>
                                    <span class="cs-badge cs-badge-info no-dot"><?= (int) $reward["oncePerUser"] === 1 ? "Once per resident" : "Can be claimed again" ?></span>
                                </div>
                                <h3 class="rw-name"><?= csEscape($reward["name"]) ?></h3>
                                <p class="rw-description"><?= csEscape($reward["description"]) ?></p>
                                <dl class="rw-numbers">
                                    <div>
                                        <dt>Left</dt>
                                        <dd class="<?= $left <= 0 ? "is-empty" : "" ?>"><?= number_format($left) ?></dd>
                                    </div>
                                    <div>
                                        <dt>Claimed</dt>
                                        <dd><?= number_format($claimed) ?></dd>
                                    </div>
                                </dl>
                            </div>
                            <div class="rw-actions">
                                <button type="button" class="cs-btn cs-btn-ghost cs-btn-sm" data-rw-edit="<?= csEscape(json_encode($editData)) ?>">
                                    <i class="bi bi-pencil" aria-hidden="true"></i> Edit
                                </button>
                                <a class="cs-btn cs-btn-ghost cs-btn-sm" href="<?= csEscape(csUrl("rewards.php", ["view" => "claims", "reward" => $id])) ?>">
                                    <i class="bi bi-people" aria-hidden="true"></i> Claims
                                </a>
                                <form method="POST" action="rewards.php" class="rw-toggle">
                                    <input type="hidden" name="token" value="<?= csEscape($formToken) ?>">
                                    <input type="hidden" name="action" value="toggle">
                                    <input type="hidden" name="rewardID" value="<?= $id ?>">
                                    <input type="hidden" name="isActive" value="<?= $active ? "" : "1" ?>">
                                    <button type="submit" class="cs-btn cs-btn-ghost cs-btn-sm">
                                        <i class="bi <?= $active ? "bi-eye-slash" : "bi-eye" ?>" aria-hidden="true"></i>
                                        <?= $active ? "Deactivate" : "Activate" ?>
                                    </button>
                                </form>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
                <div class="cs-card-footer">
                    <span>Residents redeem rewards in the app. Points and stock are checked again on the server for every claim, so stock never goes below zero.</span>
                </div>
            <?php else: ?>
                <div class="cs-empty">
                    <span class="cs-empty-icon"><i class="bi bi-gift" aria-hidden="true"></i></span>
                    <h3>No rewards yet</h3>
                    <p>Add a reward, such as a sack of rice or an umbrella, and residents can redeem it with their points.</p>
                    <?php if ($schemaReady): ?>
                        <button type="button" class="cs-btn cs-btn-primary" data-modal-open="rwCreateModal">
                            <i class="bi bi-plus-lg" aria-hidden="true"></i> Add Reward
                        </button>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <form method="GET" action="rewards.php" class="users-search rw-search" role="search">
                <input type="hidden" name="view" value="claims">
                <div class="cs-field">
                    <label class="cs-label" for="rwSearch">Search claims</label>
                    <div class="users-search-row">
                        <div class="cs-input-icon">
                            <i class="bi bi-search" aria-hidden="true"></i>
                            <input type="search" id="rwSearch" name="search" class="cs-input" value="<?= csEscape($search) ?>" placeholder="Resident name, user ID or reward">
                        </div>
                        <select name="reward" class="cs-select rw-filter" aria-label="Reward">
                            <option value="">All rewards</option>
                            <?php foreach ($rewardNames as $rid => $rname): ?>
                                <option value="<?= $rid ?>"<?= $rid === $filterReward ? " selected" : "" ?>><?= csEscape($rname) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="cs-btn cs-btn-primary">
                            <i class="bi bi-search" aria-hidden="true"></i> Search
                        </button>
                        <?php if ($search !== "" || $filterReward > 0): ?>
                            <a href="rewards.php?view=claims" class="cs-btn cs-btn-ghost">Clear</a>
                        <?php endif; ?>
                        <?php if ($claimsTotal > 0): ?>
                            <a class="cs-btn cs-btn-ghost" href="<?= csEscape(csUrl("rewards.php", array_merge($baseQuery, ["download" => "csv"]))) ?>">
                                <i class="bi bi-download" aria-hidden="true"></i> Download
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>

            <?php if ($claims): ?>
                <div class="cs-table-wrap">
                    <table class="cs-table cs-table-stack">
                        <thead>
                            <tr>
                                <th scope="col">When</th>
                                <th scope="col">Resident</th>
                                <th scope="col">Reward</th>
                                <th scope="col">Claim</th>
                                <th scope="col" class="lb-points-col">Points spent</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($claims as $claim): ?>
                                <tr>
                                    <td data-label="When"><?= csEscape(csDate($claim["createdAt"], "M j, Y · g:i A", "—")) ?></td>
                                    <td data-label="Resident">
                                        <a class="user-cell lb-user" href="<?= csEscape(csResidentUrl($claim["userID"])) ?>">
                                            <?= rwAvatar($claim) ?>
                                            <span>
                                                <span class="cs-cell-strong"><?= csEscape(rwName($claim)) ?></span>
                                                <span class="cs-cell-sub">ID <?= csEscape((string) $claim["userID"]) ?></span>
                                            </span>
                                        </a>
                                    </td>
                                    <td data-label="Reward"><?= csEscape((string) $claim["rewardName"]) ?></td>
                                    <td data-label="Claim"><span class="rw-claim-no"><?= csEscape(rwClaimNumber((int) $claim["redemptionID"])) ?></span></td>
                                    <td data-label="Points spent" class="lb-points-col">
                                        <span class="lb-change is-down">−<?= number_format((int) $claim["pointsSpent"]) ?></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="cs-card-footer">
                    <span>Showing <?= ($page - 1) * $perPage + 1 ?>–<?= ($page - 1) * $perPage + count($claims) ?> of <?= number_format($claimsTotal) ?> claims. Residents show the claim number when they receive the reward.</span>
                    <?php if ($claimPages > 1): ?>
                        <nav class="cs-pagination" aria-label="Pages">
                            <a
                                class="cs-page-btn<?= $page <= 1 ? " is-disabled" : "" ?>"
                                href="<?= csEscape(csUrl("rewards.php", array_merge($baseQuery, ["page" => $page - 1]))) ?>"
                                <?= $page <= 1 ? 'aria-disabled="true" tabindex="-1"' : "" ?>
                            ><i class="bi bi-chevron-left" aria-hidden="true"></i> Previous</a>
                            <?php for ($i = max(1, $page - 2); $i <= min($claimPages, $page + 2); $i++): ?>
                                <a
                                    class="cs-page-btn<?= $i === $page ? " is-active" : "" ?>"
                                    href="<?= csEscape(csUrl("rewards.php", array_merge($baseQuery, ["page" => $i]))) ?>"
                                    aria-label="Page <?= $i ?>"
                                    <?= $i === $page ? 'aria-current="page"' : "" ?>
                                ><?= $i ?></a>
                            <?php endfor; ?>
                            <a
                                class="cs-page-btn<?= $page >= $claimPages ? " is-disabled" : "" ?>"
                                href="<?= csEscape(csUrl("rewards.php", array_merge($baseQuery, ["page" => $page + 1]))) ?>"
                                <?= $page >= $claimPages ? 'aria-disabled="true" tabindex="-1"' : "" ?>
                            >Next <i class="bi bi-chevron-right" aria-hidden="true"></i></a>
                        </nav>
                    <?php endif; ?>
                </div>
            <?php elseif ($search !== "" || $filterReward > 0): ?>
                <div class="cs-empty">
                    <span class="cs-empty-icon"><i class="bi bi-search" aria-hidden="true"></i></span>
                    <h3>No matching claims</h3>
                    <p>No claim matches your search<?= $filterReward > 0 ? " for “" . csEscape($rewardNames[$filterReward] ?? "this reward") . "”" : "" ?>.</p>
                </div>
            <?php else: ?>
                <div class="cs-empty">
                    <span class="cs-empty-icon"><i class="bi bi-bag-check" aria-hidden="true"></i></span>
                    <h3>No claims yet</h3>
                    <p>When residents redeem a reward in the app, it is listed here.</p>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <?php include __DIR__ . "/partial/footer.php"; ?>
</main>

<?php
/** Add / Edit form (the same fields). */
function rwFormFields(string $prefix, string $token): void
{
    ?>
    <input type="hidden" name="token" value="<?= csEscape($token) ?>">
    <div class="cs-field">
        <label class="cs-label" for="<?= $prefix ?>Name">Reward name</label>
        <input type="text" id="<?= $prefix ?>Name" name="name" class="cs-input" maxlength="<?= RW_NAME_MAX ?>" placeholder="Example: Large sack of rice" required>
    </div>
    <div class="cs-field">
        <label class="cs-label" for="<?= $prefix ?>Description">Description</label>
        <textarea id="<?= $prefix ?>Description" name="description" class="cs-textarea" rows="3" maxlength="<?= RW_DESCRIPTION_MAX ?>" placeholder="What residents get, and where to pick it up" required></textarea>
    </div>
    <div class="rw-form-row">
        <div class="cs-field">
            <label class="cs-label" for="<?= $prefix ?>Points">Points required</label>
            <input type="number" id="<?= $prefix ?>Points" name="pointsRequired" class="cs-input" min="1" max="<?= RW_POINTS_MAX ?>" step="1" placeholder="150" required>
        </div>
        <div class="cs-field">
            <label class="cs-label" for="<?= $prefix ?>Quantity">Available quantity</label>
            <input type="number" id="<?= $prefix ?>Quantity" name="quantity" class="cs-input" min="0" max="<?= RW_QUANTITY_MAX ?>" step="1" placeholder="20" required>
        </div>
    </div>
    <div class="cs-field rw-photo-field" data-rw-photo>
        <span class="cs-label">Photo <span class="cs-subtle">(JPG, PNG or WEBP, up to 5 MB)</span></span>
        <div class="rw-photo-pick">
            <span class="rw-photo-preview" data-rw-preview><i class="bi bi-image" aria-hidden="true"></i></span>
            <label class="cs-btn cs-btn-ghost cs-btn-sm" for="<?= $prefix ?>Photo">
                <i class="bi bi-upload" aria-hidden="true"></i> <span data-rw-photo-label>Choose photo</span>
            </label>
            <input type="file" id="<?= $prefix ?>Photo" name="photo" class="cs-sr-only" accept="image/jpeg,image/png,image/webp" data-rw-photo-input>
        </div>
        <p class="rw-photo-error" data-rw-photo-error role="alert" hidden></p>
    </div>
    <label class="rw-check">
        <input type="checkbox" name="oncePerUser" value="1" id="<?= $prefix ?>Once" checked>
        <span>Each resident can claim this reward only once</span>
    </label>
    <label class="rw-check">
        <input type="checkbox" name="isActive" value="1" id="<?= $prefix ?>Active" checked>
        <span>Active: residents can see and redeem it</span>
    </label>
    <?php
}
?>

<!-- ADD -->
<div class="cs-modal rw-modal" id="rwCreateModal" role="dialog" aria-modal="true" aria-labelledby="rwCreateTitle">
    <div class="cs-modal-dialog">
        <form method="POST" action="rewards.php" enctype="multipart/form-data">
            <input type="hidden" name="action" value="create">
            <div class="cs-modal-header">
                <div>
                    <h2 id="rwCreateTitle">Add reward</h2>
                    <p>Residents of <?= csEscape($barangayName) ?> can redeem it with their points.</p>
                </div>
                <button type="button" class="cs-icon-btn" data-modal-close aria-label="Close"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
            </div>
            <div class="cs-modal-body">
                <?php rwFormFields("rwCreate", $formToken); ?>
            </div>
            <div class="cs-modal-footer">
                <button type="button" class="cs-btn cs-btn-ghost" data-modal-close>Cancel</button>
                <button type="submit" class="cs-btn cs-btn-primary">
                    <i class="bi bi-plus-lg" aria-hidden="true"></i> Add Reward
                </button>
            </div>
        </form>
    </div>
</div>

<!-- EDIT -->
<div class="cs-modal rw-modal" id="rwEditModal" role="dialog" aria-modal="true" aria-labelledby="rwEditTitle">
    <div class="cs-modal-dialog">
        <form method="POST" action="rewards.php" enctype="multipart/form-data">
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="rewardID" id="rwEditID">
            <input type="hidden" name="quantityLoaded" id="rwEditQuantityLoaded">
            <div class="cs-modal-header">
                <div>
                    <h2 id="rwEditTitle">Edit reward</h2>
                    <p>Residents see the changes in the app right away.</p>
                </div>
                <button type="button" class="cs-icon-btn" data-modal-close aria-label="Close"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
            </div>
            <div class="cs-modal-body">
                <?php rwFormFields("rwEdit", $formToken); ?>
            </div>
            <div class="cs-modal-footer">
                <button type="button" class="cs-btn cs-btn-ghost" data-modal-close>Cancel</button>
                <button type="submit" class="cs-btn cs-btn-primary">
                    <i class="bi bi-check-lg" aria-hidden="true"></i> Save Changes
                </button>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . "/partial/scripts.php"; ?>
<script>
(function () {
    "use strict";

    const MAX_BYTES = 5 * 1024 * 1024;
    const TYPES = ["image/jpeg", "image/png", "image/webp"];

    /* Photo preview, and a clear message for a file that cannot be used. */
    function setPreview(field, src) {
        const preview = field.querySelector("[data-rw-preview]");
        preview.textContent = "";
        if (src) {
            const img = document.createElement("img");
            img.src = src;
            img.alt = "";
            preview.appendChild(img);
        } else {
            const icon = document.createElement("i");
            icon.className = "bi bi-image";
            icon.setAttribute("aria-hidden", "true");
            preview.appendChild(icon);
        }
        field.querySelector("[data-rw-photo-label]").textContent = src ? "Change photo" : "Choose photo";
    }

    document.querySelectorAll("[data-rw-photo]").forEach((field) => {
        const input = field.querySelector("[data-rw-photo-input]");
        const error = field.querySelector("[data-rw-photo-error]");
        input.addEventListener("change", () => {
            error.hidden = true;
            const file = input.files && input.files[0];
            if (!file) return;
            let problem = "";
            if (!TYPES.includes(file.type)) problem = "Please choose a JPG, PNG or WEBP picture.";
            else if (file.size > MAX_BYTES) problem = "This picture is larger than 5 MB. Please choose a smaller one.";
            if (problem) {
                input.value = "";
                error.textContent = problem;
                error.hidden = false;
                return;
            }
            setPreview(field, URL.createObjectURL(file));
        });
    });

    /* Edit: fill the form with the reward's current details. */
    const modal = document.getElementById("rwEditModal");
    document.querySelectorAll("[data-rw-edit]").forEach((button) => {
        button.addEventListener("click", () => {
            let data;
            try {
                data = JSON.parse(button.dataset.rwEdit);
            } catch (e) {
                return;
            }
            document.getElementById("rwEditID").value = data.rewardID;
            document.getElementById("rwEditQuantityLoaded").value = data.quantity;
            document.getElementById("rwEditName").value = data.name;
            document.getElementById("rwEditDescription").value = data.description;
            document.getElementById("rwEditPoints").value = data.pointsRequired;
            document.getElementById("rwEditQuantity").value = data.quantity;
            document.getElementById("rwEditOnce").checked = !!data.oncePerUser;
            document.getElementById("rwEditActive").checked = !!data.isActive;
            const field = modal.querySelector("[data-rw-photo]");
            field.querySelector("[data-rw-photo-input]").value = "";
            field.querySelector("[data-rw-photo-error]").hidden = true;
            setPreview(field, data.photo || "");
            window.CitiSense.openModal(modal); // js/citisense.js
        });
    });
})();
</script>
</body>
</html>
