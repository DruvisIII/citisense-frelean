<?php
/*
 * CitiSense admin — Community Leaderboard.
 *
 * Summary tiles, the top three residents, then two tabs: Rankings (every
 * resident with points, searchable, downloadable as CSV) and Points History
 * (every points change, why a resident gained or lost points).
 *
 * Points are brought up to date first (partial/points.php), then ranked
 * with csPointsLeaderboard() from partial/rewards_core.php — the same file
 * and function the mobile API uses, so the app shows the same ranking.
 */

session_start();

require_once __DIR__ . "/../config/database.php";

if (!isset($_SESSION["admin_id"])) {
    header("Location: login.php");
    exit;
}

$barangayID = (string) ($_SESSION["barangay_id"] ?? "");

if ($barangayID === "") {
    die("Barangay ID is missing from the session.");
}

require_once __DIR__ . "/partial/helpers.php";
require_once __DIR__ . "/partial/schema.php";
require_once __DIR__ . "/partial/points.php";

$schemaReady = csEnsureSchema($conn);
$leaders = [];
$history = [];
$historyTotal = 0;

$view = ($_GET["view"] ?? "") === "history" ? "history" : "rankings";
$search = mb_substr(trim((string) ($_GET["search"] ?? "")), 0, 100);
$page = max(1, (int) ($_GET["page"] ?? 1));
$perPage = 25;

// Barangay name for the location chip (same query as the Dashboard).
$stmt = $conn->prepare("SELECT barangayName FROM barangay WHERE barangayID = ? LIMIT 1");
$stmt->bind_param("s", $barangayID);
$stmt->execute();
$result = $stmt->get_result();
$barangayName = $result->num_rows === 1 ? $result->fetch_assoc()["barangayName"] : "Unknown Barangay";
$stmt->close();

if ($schemaReady) {
    csRecalculatePoints($conn, $barangayID, (string) $_SESSION["admin_id"]);
    $leaders = csPointsLeaderboard($conn, $barangayID);

    // Points history: every change, newest first, one page at a time.
    $where = "pl.barangayID = ?";
    $types = "s";
    $params = [$barangayID];
    if ($search !== "" && $view === "history") {
        $like = "%" . $search . "%";
        $where .= " AND (pl.userID LIKE ? OR pl.reportID LIKE ? OR CONCAT_WS(' ', u.firstName, u.lastName) LIKE ?)";
        $types .= "sss";
        array_push($params, $like, $like, $like);
    }

    $stmt = $conn->prepare("SELECT COUNT(*) FROM points_log pl LEFT JOIN users u ON u.userID = pl.userID WHERE $where");
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $historyTotal = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();

    if ($view === "history") {
        $page = min($page, max(1, (int) ceil($historyTotal / $perPage)));
        $offset = ($page - 1) * $perPage;
        $stmt = $conn->prepare(
            "SELECT pl.reportID, pl.userID, pl.pointsChange, pl.classification, pl.reason, pl.createdAt,
                    u.firstName, u.lastName, u.profilePic
             FROM points_log pl
             LEFT JOIN users u ON u.userID = pl.userID
             WHERE $where
             ORDER BY pl.createdAt DESC, pl.logID DESC
             LIMIT $perPage OFFSET $offset"
        );
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $history = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}

$values = csPointValues();
$totalPoints = array_sum(array_column($leaders, "points"));
$topThree = array_slice($leaders, 0, 3);

/** "Ana Cruz", or "Resident USR004" when the name is missing. */
function lbName(array $row): string
{
    $name = trim(($row["firstName"] ?? "") . " " . ($row["lastName"] ?? ""));
    return $name !== "" ? $name : "Resident " . ($row["userID"] ?? "");
}

/** Profile picture, or the resident's initials (same as the Residents page). */
function lbAvatar(array $row, string $class = "user-avatar"): string
{
    $pic = trim((string) ($row["profilePic"] ?? ""));
    $src = $pic !== "" ? csMediaUrl($pic) : "";
    $initials = strtoupper(mb_substr($row["firstName"] ?? "?", 0, 1) . mb_substr($row["lastName"] ?? "", 0, 1));
    $inner = $src !== "" ? '<img src="' . csEscape($src) . '" alt="">' : csEscape($initials);
    return '<span class="cs-avatar ' . $class . '">' . $inner . "</span>";
}

function lbOrdinal(int $n): string
{
    $suffix = ($n % 100 >= 11 && $n % 100 <= 13) ? "th" : (["th", "st", "nd", "rd"][$n % 10] ?? "th");
    return $n . $suffix;
}

// Download Leaderboard: the same ranking as a CSV file.
if (($_GET["download"] ?? "") === "csv") {
    $file = "leaderboard-" . preg_replace("/[^A-Za-z0-9]+/", "-", $barangayName) . "-" . date("Y-m-d") . ".csv";
    header("Content-Type: text/csv; charset=utf-8");
    header('Content-Disposition: attachment; filename="' . $file . '"');
    $out = fopen("php://output", "w");
    fwrite($out, "\xEF\xBB\xBF"); // so Excel reads names with accents correctly
    fputcsv($out, ["Rank", "Resident", "User ID", "Reports counted", "Points"]);
    foreach ($leaders as $row) {
        fputcsv($out, [(int) $row["rank"], lbName($row), (string) $row["userID"], (int) $row["reports"], (int) $row["points"]]);
    }
    fclose($out);
    exit;
}

// Rankings search: by name or user ID. Ranks stay as in the full list.
$rankRows = $leaders;
if ($search !== "" && $view === "rankings") {
    $needle = mb_strtolower($search);
    $rankRows = array_values(array_filter($leaders, function ($row) use ($needle) {
        return str_contains(mb_strtolower(lbName($row)), $needle)
            || str_contains(mb_strtolower((string) $row["userID"]), $needle);
    }));
}

$historyPages = max(1, (int) ceil($historyTotal / $perPage));
$baseQuery = ["view" => $view === "history" ? "history" : "", "search" => $search];

$pageTitle = "Leaderboard";
$pageStyles = ["users.css", "reports.css", "leaderboard.css"]; // users.css: tabs, search, avatars; reports.css: report details panel
include __DIR__ . "/partial/head.php";
?>
<body>

<?php include __DIR__ . "/partial/sidebar.php"; ?>

<main class="cs-main" id="main-content">

    <header class="lb-header">
        <div>
            <h1>Leaderboard</h1>
            <p>
                See which residents help the barangay the most. Residents earn points when you accept their
                reports, and they see the same ranking in the CitiSense app.
            </p>
            <div class="lb-header-actions">
                <span class="cs-location-chip">
                    <i class="bi bi-geo-alt-fill" aria-hidden="true"></i>
                    <?= csEscape($barangayName) ?>
                </span>
                <?php if ($leaders): ?>
                    <a class="cs-btn cs-btn-ghost" href="leaderboard.php?download=csv">
                        <i class="bi bi-download" aria-hidden="true"></i>
                        Download Leaderboard
                    </a>
                <?php endif; ?>
            </div>
        </div>
        <span class="lb-mascot" aria-hidden="true">
            <img src="../css/images/mascot-login.png" alt="">
            <i class="bi bi-trophy-fill"></i>
        </span>
    </header>

    <?php if (!$schemaReady): ?>
        <?= csSchemaNotice() ?>
    <?php endif; ?>

    <section class="cs-stat-grid lb-stats" aria-label="Summary">
        <div class="cs-stat">
            <span class="cs-icon-circle cs-tone-primary"><i class="bi bi-people" aria-hidden="true"></i></span>
            <span>
                <span class="cs-stat-value"><?= number_format(count($leaders)) ?></span>
                <span class="cs-stat-label"><?= count($leaders) === 1 ? "Resident" : "Residents" ?> with points</span>
            </span>
        </div>
        <div class="cs-stat">
            <span class="cs-icon-circle cs-tone-pending"><i class="bi bi-star" aria-hidden="true"></i></span>
            <span>
                <span class="cs-stat-value"><?= number_format($totalPoints) ?></span>
                <span class="cs-stat-label">Points earned in total</span>
            </span>
        </div>
        <div class="cs-stat">
            <span class="cs-icon-circle lb-tone-gold"><i class="bi bi-trophy" aria-hidden="true"></i></span>
            <span class="lb-stat-text">
                <?php if ($leaders): ?>
                    <span class="cs-stat-value lb-stat-name"><?= csEscape(lbName($leaders[0])) ?></span>
                    <?php $tiedTop = count(array_filter($leaders, fn ($row) => (int) $row["rank"] === 1)) - 1; ?>
                    <span class="cs-stat-label">
                        <?= $tiedTop > 0 ? "Tied for top" : "Top resident" ?> · <?= number_format((int) $leaders[0]["points"]) ?> points<?= $tiedTop > 0 ? " · +" . $tiedTop . " more" : "" ?>
                    </span>
                <?php else: ?>
                    <span class="cs-stat-value">—</span>
                    <span class="cs-stat-label">No top resident yet</span>
                <?php endif; ?>
            </span>
        </div>
    </section>

    <section class="cs-card lb-earn" aria-label="How residents earn points">
        <i class="bi bi-info-circle" aria-hidden="true"></i>
        <strong>How do residents earn points?</strong>
        <span class="cs-badge cs-badge-resolved no-dot">+<?= (int) $values["original"] ?> main report accepted</span>
        <span class="cs-badge cs-badge-pending no-dot">+<?= (int) $values["duplicate"] ?> duplicate accepted</span>
        <span class="cs-badge cs-badge-overdue no-dot">points removed if reopened or rejected</span>
    </section>

    <?php if ($topThree): ?>
        <section class="lb-top" aria-labelledby="lbTopHeading">
            <h2 id="lbTopHeading" class="cs-section-title">Top residents</h2>
            <div class="lb-top-grid">
                <?php foreach ($topThree as $row): ?>
                    <?php $rank = (int) $row["rank"]; ?>
                    <a class="lb-top-card<?= $rank <= 3 ? " is-rank-" . $rank : "" ?>" href="<?= csEscape(csResidentUrl($row["userID"])) ?>">
                        <span class="lb-top-medal">
                            <i class="bi bi-trophy-fill" aria-hidden="true"></i>
                            <?= lbOrdinal($rank) ?>
                        </span>
                        <?= lbAvatar($row, "lb-top-avatar") ?>
                        <span class="lb-top-name"><?= csEscape(lbName($row)) ?></span>
                        <span class="cs-cell-sub">
                            ID <?= csEscape((string) $row["userID"]) ?> ·
                            <?= number_format((int) $row["reports"]) ?> <?= (int) $row["reports"] === 1 ? "report" : "reports" ?> counted
                        </span>
                        <span class="lb-top-points"><strong><?= number_format((int) $row["points"]) ?></strong> points</span>
                    </a>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <section class="cs-card lb-main">
        <nav class="users-tabs" aria-label="Leaderboard lists">
            <a href="<?= csEscape(csUrl("leaderboard.php")) ?>"
               class="users-tab<?= $view === "rankings" ? " is-active" : "" ?>"<?= $view === "rankings" ? ' aria-current="page"' : "" ?>>
                <i class="bi bi-trophy" aria-hidden="true"></i> Rankings
                <span class="users-tab-count"><?= number_format(count($leaders)) ?></span>
            </a>
            <a href="<?= csEscape(csUrl("leaderboard.php", ["view" => "history"])) ?>"
               class="users-tab<?= $view === "history" ? " is-active" : "" ?>"<?= $view === "history" ? ' aria-current="page"' : "" ?>>
                <i class="bi bi-clock-history" aria-hidden="true"></i> Points History
                <span class="users-tab-count"><?= number_format($historyTotal) ?></span>
            </a>
        </nav>

        <form method="GET" action="leaderboard.php" class="users-search" role="search">
            <?php if ($view === "history"): ?>
                <input type="hidden" name="view" value="history">
            <?php endif; ?>
            <div class="cs-field">
                <label class="cs-label" for="lbSearch"><?= $view === "history" ? "Search points history" : "Search residents" ?></label>
                <div class="users-search-row">
                    <div class="cs-input-icon">
                        <i class="bi bi-search" aria-hidden="true"></i>
                        <input
                            type="search"
                            id="lbSearch"
                            name="search"
                            class="cs-input"
                            placeholder="<?= $view === "history" ? "Type a name, user ID or report ID…" : "Type a resident name or user ID…" ?>"
                            value="<?= csEscape($search) ?>"
                            autocomplete="off"
                        >
                    </div>
                    <button type="submit" class="cs-btn cs-btn-primary">
                        <i class="bi bi-search" aria-hidden="true"></i>
                        Search
                    </button>
                    <?php if ($search !== ""): ?>
                        <a href="<?= csEscape(csUrl("leaderboard.php", ["view" => $baseQuery["view"]])) ?>" class="cs-btn cs-btn-ghost">Clear</a>
                    <?php endif; ?>
                </div>
            </div>
        </form>

        <?php if ($view === "rankings"): ?>
            <?php if ($rankRows): ?>
                <div class="cs-table-wrap">
                    <table class="cs-table cs-table-stack lb-table">
                        <thead>
                            <tr>
                                <th scope="col" class="lb-rank-col">Rank</th>
                                <th scope="col">Resident</th>
                                <th scope="col" class="lb-count-col">Reports counted</th>
                                <th scope="col" class="lb-share-col">Share of points</th>
                                <th scope="col" class="lb-points-col">Points</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rankRows as $row): ?>
                                <?php
                                $id = (string) $row["userID"];
                                $rank = (int) $row["rank"];
                                $share = $totalPoints > 0 ? (int) round((int) $row["points"] * 100 / $totalPoints) : 0;
                                ?>
                                <tr<?= $rank === 1 ? ' class="lb-row-first"' : "" ?>>
                                    <td data-label="Rank" class="lb-rank-col">
                                        <span class="lb-rank<?= $rank <= 3 ? " is-top is-top-" . $rank : "" ?>">
                                            <?php if ($rank <= 3): ?>
                                                <i class="bi bi-trophy-fill" aria-hidden="true"></i>
                                            <?php endif; ?>
                                            <?= $rank ?>
                                        </span>
                                    </td>
                                    <td data-label="">
                                        <a class="user-cell lb-user" href="<?= csEscape(csUrl("users.php", ["user" => $id])) ?>">
                                            <?= lbAvatar($row) ?>
                                            <span>
                                                <span class="cs-cell-strong"><?= csEscape(lbName($row)) ?></span>
                                                <span class="cs-cell-sub">ID <?= csEscape($id) ?></span>
                                            </span>
                                        </a>
                                    </td>
                                    <td data-label="Reports counted" class="lb-count-col"><?= number_format((int) $row["reports"]) ?></td>
                                    <td data-label="Share of points" class="lb-share-col">
                                        <span class="lb-share">
                                            <span class="lb-share-bar" role="img" aria-label="<?= $share ?>% of all points">
                                                <span style="width: <?= max($share, 2) ?>%"></span>
                                            </span>
                                            <span class="lb-share-value"><?= $share ?>%</span>
                                        </span>
                                    </td>
                                    <td data-label="Points" class="lb-points-col">
                                        <strong class="lb-points"><?= number_format((int) $row["points"]) ?></strong>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="cs-card-footer">
                    <span>Each problem counts once per resident. Tied residents share the same rank.</span>
                </div>
            <?php elseif ($leaders): ?>
                <div class="cs-empty">
                    <span class="cs-empty-icon"><i class="bi bi-search" aria-hidden="true"></i></span>
                    <h3>No matching residents</h3>
                    <p>No resident with points matches “<?= csEscape($search) ?>”.</p>
                </div>
            <?php else: ?>
                <div class="cs-empty">
                    <span class="cs-empty-icon"><i class="bi bi-trophy" aria-hidden="true"></i></span>
                    <h3>No points yet</h3>
                    <p>Residents earn points when you accept their reports. They will be ranked here.</p>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <?php if ($history): ?>
                <div class="cs-table-wrap">
                    <table class="cs-table cs-table-stack">
                        <thead>
                            <tr>
                                <th scope="col">When</th>
                                <th scope="col">Resident</th>
                                <th scope="col">Report</th>
                                <th scope="col">Reason</th>
                                <th scope="col" class="lb-points-col">Change</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($history as $log): ?>
                                <?php $change = (int) $log["pointsChange"]; ?>
                                <tr>
                                    <td data-label="When"><?= csEscape(csDate($log["createdAt"], "M j, Y · g:i A", "—")) ?></td>
                                    <td data-label="Resident">
                                        <a class="user-cell lb-user" href="<?= csEscape(csResidentUrl($log["userID"])) ?>">
                                            <?= lbAvatar($log, "lb-history-avatar") ?>
                                            <span class="cs-cell-strong"><?= csEscape(lbName($log)) ?></span>
                                        </a>
                                    </td>
                                    <td data-label="Report">
                                        <?php /* Opens the shared report details panel here (partial/report_drawer.php). */ ?>
                                        <a class="users-link lb-report-link" <?= csViewReportAttrs($log["reportID"]) ?>><?= csEscape((string) $log["reportID"]) ?></a>
                                    </td>
                                    <td data-label="Reason"><?= csEscape((string) $log["reason"]) ?></td>
                                    <td data-label="Change" class="lb-points-col">
                                        <span class="lb-change <?= $change >= 0 ? "is-up" : "is-down" ?>"><?= $change >= 0 ? "+" : "−" ?><?= abs($change) ?></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="cs-card-footer">
                    <span>Showing <?= ($page - 1) * $perPage + 1 ?>–<?= ($page - 1) * $perPage + count($history) ?> of <?= number_format($historyTotal) ?> points changes</span>
                    <?php if ($historyPages > 1): ?>
                        <nav class="cs-pagination" aria-label="Pages">
                            <a
                                class="cs-page-btn<?= $page <= 1 ? " is-disabled" : "" ?>"
                                href="<?= csEscape(csUrl("leaderboard.php", array_merge($baseQuery, ["page" => $page - 1]))) ?>"
                                <?= $page <= 1 ? 'aria-disabled="true" tabindex="-1"' : "" ?>
                            ><i class="bi bi-chevron-left" aria-hidden="true"></i> Previous</a>
                            <?php for ($i = max(1, $page - 2); $i <= min($historyPages, $page + 2); $i++): ?>
                                <a
                                    class="cs-page-btn<?= $i === $page ? " is-active" : "" ?>"
                                    href="<?= csEscape(csUrl("leaderboard.php", array_merge($baseQuery, ["page" => $i]))) ?>"
                                    aria-label="Page <?= $i ?>"
                                    <?= $i === $page ? 'aria-current="page"' : "" ?>
                                ><?= $i ?></a>
                            <?php endfor; ?>
                            <a
                                class="cs-page-btn<?= $page >= $historyPages ? " is-disabled" : "" ?>"
                                href="<?= csEscape(csUrl("leaderboard.php", array_merge($baseQuery, ["page" => $page + 1]))) ?>"
                                <?= $page >= $historyPages ? 'aria-disabled="true" tabindex="-1"' : "" ?>
                            >Next <i class="bi bi-chevron-right" aria-hidden="true"></i></a>
                        </nav>
                    <?php endif; ?>
                </div>
            <?php elseif ($search !== ""): ?>
                <div class="cs-empty">
                    <span class="cs-empty-icon"><i class="bi bi-search" aria-hidden="true"></i></span>
                    <h3>No matching points changes</h3>
                    <p>Nothing in the points history matches “<?= csEscape($search) ?>”.</p>
                </div>
            <?php else: ?>
                <div class="cs-empty">
                    <span class="cs-empty-icon"><i class="bi bi-clock-history" aria-hidden="true"></i></span>
                    <h3>Nothing yet</h3>
                    <p>Points changes appear here when you review reports.</p>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <?php include __DIR__ . "/partial/footer.php"; ?>
</main>

<?php include __DIR__ . "/partial/report_drawer.php"; ?>

<?php include __DIR__ . "/partial/scripts.php"; ?>
<?php include __DIR__ . "/partial/report_drawer_scripts.php"; ?>
<script>
/*
 * Tabs, search, Clear and page buttons load the page again. Keep the
 * Rankings / Points History box where it was on the screen instead of
 * jumping back to the top. The box's distance from the top of the window
 * is remembered (not the page scroll), so it also lands right when the
 * pictures above it finish loading later.
 */
(function () {
    "use strict";
    const KEY = "csLeaderboardListTop";
    const box = document.querySelector(".lb-main");
    if (!box) return;

    function remember() {
        try {
            sessionStorage.setItem(KEY, String(box.getBoundingClientRect().top));
        } catch (error) { /* private mode: just scroll to the top as before */ }
    }

    box.addEventListener("click", (event) => {
        if (event.target.closest(".users-tabs a, .cs-pagination a, .users-search a")) remember();
    });
    box.addEventListener("submit", remember);

    let saved = null;
    try {
        saved = sessionStorage.getItem(KEY);
        sessionStorage.removeItem(KEY);
    } catch (error) {
        saved = null;
    }
    if (saved === null || !isFinite(Number(saved))) return;

    if ("scrollRestoration" in history) history.scrollRestoration = "manual";
    function restore() {
        window.scrollTo(0, window.scrollY + box.getBoundingClientRect().top - Number(saved));
    }
    restore();
    window.addEventListener("load", restore, { once: true });
})();
</script>
</body>
</html>
