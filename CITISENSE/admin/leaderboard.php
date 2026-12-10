<?php
/*
 * CitiSense admin — Community Leaderboard.
 *
 * Residents of the barangay ranked by their points, with the latest points
 * changes underneath (why each resident gained or lost points).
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
$recent = [];

if ($schemaReady) {
    csRecalculatePoints($conn, $barangayID, (string) $_SESSION["admin_id"]);
    $leaders = csPointsLeaderboard($conn, $barangayID);

    $stmt = $conn->prepare(
        "SELECT pl.reportID, pl.userID, pl.pointsChange, pl.classification, pl.reason, pl.createdAt,
                u.firstName, u.lastName
         FROM points_log pl
         LEFT JOIN users u ON u.userID = pl.userID
         WHERE pl.barangayID = ?
         ORDER BY pl.createdAt DESC, pl.logID DESC
         LIMIT 15"
    );
    $stmt->bind_param("s", $barangayID);
    $stmt->execute();
    $recent = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}

$values = csPointValues();
$totalPoints = array_sum(array_column($leaders, "points"));

$pageTitle = "Leaderboard";
$pageStyles = ["users.css", "reports.css", "leaderboard.css"]; // reports.css: report details panel
include __DIR__ . "/partial/head.php";
?>
<body>

<?php include __DIR__ . "/partial/sidebar.php"; ?>

<main class="cs-main" id="main-content">

    <header class="cs-page-header">
        <div>
            <h1>Leaderboard</h1>
            <p>
                Residents earn <?= (int) $values["original"] ?> points for a main report and
                <?= (int) $values["duplicate"] ?> points for a duplicate report, once you accept it.
                Each problem counts once per resident. Residents see the same ranking in the app.
            </p>
        </div>
        <div class="users-total">
            <span class="cs-icon-circle"><i class="bi bi-trophy" aria-hidden="true"></i></span>
            <span>
                <strong><?= number_format(count($leaders)) ?></strong>
                <?= count($leaders) === 1 ? "resident" : "residents" ?> with points
            </span>
        </div>
    </header>

    <?php if (!$schemaReady): ?>
        <?= csSchemaNotice() ?>
    <?php endif; ?>

    <section class="cs-card">
        <div class="cs-card-header">
            <div>
                <h2>Rankings</h2>
                <p><?= number_format($totalPoints) ?> points earned in your barangay</p>
            </div>
        </div>

        <?php if ($leaders): ?>
            <div class="cs-table-wrap">
                <table class="cs-table cs-table-stack lb-table">
                    <thead>
                        <tr>
                            <th scope="col" class="lb-rank-col">Rank</th>
                            <th scope="col">Resident</th>
                            <th scope="col" class="lb-count-col">Reports counted</th>
                            <th scope="col" class="lb-points-col">Points</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($leaders as $row): ?>
                            <?php
                            $id = (string) $row["userID"];
                            $profilePic = trim((string) ($row["profilePic"] ?? ""));
                            $profileImageSrc = $profilePic !== "" ? csMediaUrl($profilePic) : "";
                            $fullName = trim(($row["firstName"] ?? "") . " " . ($row["lastName"] ?? ""));
                            $displayName = $fullName !== "" ? $fullName : "Resident " . $id;
                            $initials = strtoupper(mb_substr($row["firstName"] ?? "?", 0, 1) . mb_substr($row["lastName"] ?? "", 0, 1));
                            $rank = (int) $row["rank"];
                            ?>
                            <tr>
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
                                        <span class="cs-avatar user-avatar">
                                            <?php if ($profileImageSrc !== ""): ?>
                                                <img src="<?= csEscape($profileImageSrc) ?>" alt="">
                                            <?php else: ?>
                                                <?= csEscape($initials) ?>
                                            <?php endif; ?>
                                        </span>
                                        <span>
                                            <span class="cs-cell-strong"><?= csEscape($displayName) ?></span>
                                            <span class="cs-cell-sub">ID <?= csEscape($id) ?></span>
                                        </span>
                                    </a>
                                </td>
                                <td data-label="Reports counted" class="lb-count-col"><?= number_format((int) $row["reports"]) ?></td>
                                <td data-label="Points" class="lb-points-col">
                                    <strong class="lb-points"><?= number_format((int) $row["points"]) ?></strong>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="cs-empty">
                <span class="cs-empty-icon"><i class="bi bi-trophy" aria-hidden="true"></i></span>
                <h3>No points yet</h3>
                <p>Residents earn points when you accept their reports. They will be ranked here.</p>
            </div>
        <?php endif; ?>
    </section>

    <section class="cs-card lb-history">
        <div class="cs-card-header">
            <div>
                <h2>Latest points changes</h2>
                <p>Why residents gained or lost points</p>
            </div>
        </div>

        <?php if ($recent): ?>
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
                        <?php foreach ($recent as $log): ?>
                            <?php
                            $name = trim(($log["firstName"] ?? "") . " " . ($log["lastName"] ?? ""));
                            $change = (int) $log["pointsChange"];
                            ?>
                            <tr>
                                <td data-label="When"><?= csEscape(csDate($log["createdAt"], "M j, Y · g:i A", "—")) ?></td>
                                <td data-label="Resident"><?= csEscape($name !== "" ? $name : (string) $log["userID"]) ?></td>
                                <td data-label="Report">
                                    <?php /* Opens the shared report details panel here (partial/report_drawer.php). */ ?>
                                    <a class="users-link" <?= csViewReportAttrs($log["reportID"]) ?>><?= csEscape((string) $log["reportID"]) ?></a>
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
        <?php else: ?>
            <div class="cs-empty">
                <span class="cs-empty-icon"><i class="bi bi-clock-history" aria-hidden="true"></i></span>
                <h3>Nothing yet</h3>
                <p>Points changes appear here when you review reports.</p>
            </div>
        <?php endif; ?>
    </section>

    <?php include __DIR__ . "/partial/footer.php"; ?>
</main>

<?php include __DIR__ . "/partial/report_drawer.php"; ?>

<?php include __DIR__ . "/partial/scripts.php"; ?>
<?php include __DIR__ . "/partial/report_drawer_scripts.php"; ?>
</body>
</html>
